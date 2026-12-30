<?php
declare(strict_types=1);

namespace Nexus;

final class Transactions
{
    public const STATUSES = ['pending_approval', 'queued', 'processing', 'retrying', 'completed', 'failed', 'rejected'];

    public function __construct(private readonly Database $db, private readonly Integrations $integrations, private readonly Audit $audit) {}

    /**
     * Validates, maps and stores an incoming invoice.
     * Sending the same invoice again returns the first transaction instead of making a second one.
     */
    public function receive(array $integration, array $payload, ?array $user = null): array
    {
        if ($integration['status'] !== 'active') throw new ApiError(409, 'integration_disabled', 'This integration is disabled.');

        return $this->db->transaction(function () use ($integration, $payload, $user) {
            $mapping = $this->integrations->activeMapping($integration['id']);
            ['data' => $data, 'errors' => $errors] = MappingEngine::map($mapping['fields'], $payload);
            if ($errors) throw new ApiError(422, 'validation_failed', 'The invoice has invalid fields.', $errors);

            $hash = hash('sha256', self::canonical($payload));
            $existing = $this->db->one('SELECT id, payload_hash, status FROM transactions WHERE integration_id = ? AND reference = ?', [$integration['id'], $data['invoice_number']]);
            if ($existing) {
                if (!hash_equals($existing['payload_hash'], $hash)) {
                    throw new ApiError(409, 'reference_conflict', "Invoice {$data['invoice_number']} was already received with different details.");
                }
                $this->log($existing['id'], 'duplicate_ignored', []);
                return ['id' => $existing['id'], 'status' => $existing['status'], 'duplicate' => true];
            }

            $steps = $this->db->all('SELECT sequence, approver_role FROM approval_steps WHERE integration_id = ? AND above_cents < ? ORDER BY sequence', [$integration['id'], Money::cents($data['amount'])]);
            $now = time();
            $status = $steps ? 'pending_approval' : 'queued';
            $id = $this->db->insert('transactions', [
                'organization_id' => $integration['organization_id'], 'integration_id' => $integration['id'], 'mapping_config_id' => $mapping['id'],
                'reference' => $data['invoice_number'], 'payload_hash' => $hash,
                'source_payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'mapped_payload' => json_encode($data, JSON_THROW_ON_ERROR),
                'submitted_by' => $user['id'] ?? null, 'status' => $status, 'run_at' => $steps ? null : $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->log($id, 'received', ['mapping_version' => $mapping['version']]);
            foreach ($steps as $index => $step) {
                $this->db->insert('approval_requests', ['transaction_id' => $id, 'sequence' => $step['sequence'], 'approver_role' => $step['approver_role'], 'status' => $index === 0 ? 'pending' : 'waiting']);
            }
            if ($steps) $this->log($id, 'approval_requested', ['approvers' => array_column($steps, 'approver_role')]);
            return ['id' => $id, 'status' => $status, 'duplicate' => false];
        });
    }

    public function list(int $organizationId, int $page, ?string $status): array
    {
        if ($status !== null && !in_array($status, self::STATUSES, true)) throw new ApiError(422, 'validation_failed', 'Unknown status.');
        $where = $status === null ? '' : 'AND t.status = ?';
        $params = $status === null ? [$organizationId] : [$organizationId, $status];
        $rows = $this->db->all(
            "SELECT t.id, t.reference, t.status, t.attempts, t.last_error, t.created_at, t.mapped_payload, i.name AS integration
             FROM transactions t JOIN integrations i ON i.id = t.integration_id
             WHERE t.organization_id = ? $where ORDER BY t.id DESC LIMIT 21 OFFSET ?",
            [...$params, ($page - 1) * 20],
        );
        return ['data' => array_map(self::present(...), array_slice($rows, 0, 20)), 'page' => $page, 'has_more' => count($rows) > 20];
    }

    public function get(int $organizationId, int $id): array
    {
        $row = $this->db->one(
            'SELECT t.*, i.name AS integration, m.version AS mapping_version, u.name AS submitted_by_name
             FROM transactions t JOIN integrations i ON i.id = t.integration_id JOIN mapping_configs m ON m.id = t.mapping_config_id
             LEFT JOIN users u ON u.id = t.submitted_by WHERE t.id = ? AND t.organization_id = ?',
            [$id, $organizationId],
        ) ?? throw ApiError::notFound();
        unset($row['payload_hash'], $row['organization_id'], $row['submitted_by']);
        $row['source_payload'] = json_decode($row['source_payload'], true);
        $row['approvals'] = $this->db->all(
            'SELECT a.sequence, a.approver_role, a.status, a.comment, a.reviewed_at, u.name AS reviewer
             FROM approval_requests a LEFT JOIN users u ON u.id = a.reviewer_id WHERE a.transaction_id = ? ORDER BY a.sequence',
            [$id],
        );
        $row['logs'] = array_map(
            fn ($l) => ['details' => json_decode($l['details'], true)] + $l,
            $this->db->all('SELECT event, details, created_at FROM transaction_logs WHERE transaction_id = ? ORDER BY id', [$id]),
        );
        return self::present($row);
    }

    public function retry(array $user, int $id): void
    {
        $this->db->transaction(function () use ($user, $id) {
            $transaction = $this->get($user['organization_id'], $id);
            $changed = $this->db->execute(
                "UPDATE transactions SET status = 'queued', attempts = 0, run_at = ?, updated_at = ? WHERE id = ? AND status = 'failed'",
                [time(), time(), $id],
            );
            if (!$changed) throw new ApiError(409, 'not_failed', 'Only a failed transaction can be retried.');
            $this->log($id, 'manual_retry', ['by' => $user['name']]);
            $this->audit->record($user['organization_id'], $user['id'], 'transaction.retried', ['reference' => $transaction['reference']]);
        });
    }

    public function dashboard(int $organizationId): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM transactions WHERE organization_id = ? GROUP BY status', [$organizationId]) as $row) {
            $counts[$row['status']] = $row['n'];
        }
        $finished = $counts['completed'] + $counts['failed'];
        return [
            'counts' => $counts,
            'success_rate' => $finished ? round($counts['completed'] / $finished * 100, 1) : null,
            'recent' => array_slice($this->list($organizationId, 1, null)['data'], 0, 5),
            'notifications' => $this->db->all('SELECT id, transaction_id, message, created_at FROM notifications WHERE organization_id = ? ORDER BY id DESC LIMIT 5', [$organizationId]),
        ];
    }

    public function log(int $id, string $event, array $details): void
    {
        $this->db->insert('transaction_logs', ['transaction_id' => $id, 'event' => $event, 'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 'created_at' => time()]);
    }

    private static function present(array $row): array
    {
        $row['mapped_payload'] = json_decode($row['mapped_payload'], true);
        return $row;
    }

    /** The same data in a different key order must give the same hash. */
    private static function canonical(array $value): string
    {
        $sort = function (array $a) use (&$sort): array {
            if (!array_is_list($a)) ksort($a);
            return array_map(fn ($v) => is_array($v) ? $sort($v) : $v, $a);
        };
        return json_encode($sort($value), JSON_THROW_ON_ERROR);
    }
}
