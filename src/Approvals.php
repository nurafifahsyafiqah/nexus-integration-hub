<?php
declare(strict_types=1);

namespace Nexus;

final class Approvals
{
    public function __construct(private readonly Database $db, private readonly Transactions $transactions, private readonly Audit $audit) {}

    /** Requests this user could decide now. */
    public function pending(array $user): array
    {
        $rows = $this->db->all(
            "SELECT a.id, a.approver_role, a.sequence, t.id AS transaction_id, t.reference, t.mapped_payload, t.created_at
             FROM approval_requests a JOIN transactions t ON t.id = a.transaction_id
             WHERE t.organization_id = ? AND a.status = 'pending' AND a.approver_role = ? AND t.submitted_by IS NOT ? ORDER BY a.id",
            [$user['organization_id'], $user['role'], $user['id']],
        );
        return array_map(fn ($r) => ['mapped_payload' => json_decode($r['mapped_payload'], true)] + $r, $rows);
    }

    public function decide(array $user, int $requestId, bool $approve, string $comment): void
    {
        $comment = trim($comment);
        if (strlen($comment) > 500) throw new ApiError(422, 'validation_failed', 'Keep the comment under 500 characters.');
        if (!$approve && $comment === '') throw new ApiError(422, 'validation_failed', 'Give a reason for rejecting.', ['comment' => 'Required when rejecting.']);

        $this->db->transaction(function () use ($user, $requestId, $approve, $comment) {
            $request = $this->db->one(
                'SELECT a.*, t.reference, t.submitted_by FROM approval_requests a JOIN transactions t ON t.id = a.transaction_id WHERE a.id = ? AND t.organization_id = ?',
                [$requestId, $user['organization_id']],
            ) ?? throw ApiError::notFound();
            if ($request['approver_role'] !== $user['role']) throw new ApiError(403, 'forbidden', "Only a {$request['approver_role']} can decide this step.");
            if ($request['submitted_by'] === $user['id']) throw new ApiError(403, 'own_request', 'You cannot approve an invoice you submitted.');
            if ($request['status'] !== 'pending') throw new ApiError(409, 'not_pending', 'This step is not waiting for a decision.');

            $id = $request['transaction_id'];
            $now = time();
            $result = $approve ? 'approved' : 'rejected';
            $this->db->execute('UPDATE approval_requests SET status = ?, reviewer_id = ?, comment = ?, reviewed_at = ? WHERE id = ?', [$result, $user['id'], $comment ?: null, $now, $requestId]);
            $this->transactions->log($id, "approval_$result", ['by' => $user['name'], 'role' => $user['role'], 'comment' => $comment]);
            $this->audit->record($user['organization_id'], $user['id'], "invoice.$result", ['reference' => $request['reference'], 'step' => $request['sequence']]);

            if (!$approve) {
                $this->db->execute("UPDATE approval_requests SET status = 'cancelled' WHERE transaction_id = ? AND status = 'waiting'", [$id]);
                $this->db->execute("UPDATE transactions SET status = 'rejected', updated_at = ? WHERE id = ?", [$now, $id]);
                return;
            }
            $next = $this->db->one("SELECT id FROM approval_requests WHERE transaction_id = ? AND status = 'waiting' ORDER BY sequence LIMIT 1", [$id]);
            if ($next) $this->db->execute("UPDATE approval_requests SET status = 'pending' WHERE id = ?", [$next['id']]);
            else {
                $this->db->execute("UPDATE transactions SET status = 'queued', run_at = ?, updated_at = ? WHERE id = ?", [$now, $now, $id]);
                $this->transactions->log($id, 'queued', []);
            }
        });
    }
}
