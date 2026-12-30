<?php
declare(strict_types=1);

namespace Nexus;

/** Sends queued transactions. Several workers can run at once. */
final class Worker
{
    public const MAX_ATTEMPTS = 4;
    private const BASE_SECONDS = 2;
    private const STALE_SECONDS = 60; // longer than the 10-second request timeout

    public function __construct(
        private readonly Database $db,
        private readonly Transactions $transactions,
        private readonly Secrets $secrets,
        private readonly Destination $destination,
    ) {}

    /** Processes one due transaction. Returns false when there is nothing to do. */
    public function runOnce(?int $now = null): bool
    {
        $now ??= time();
        $job = $this->claim($now);
        if (!$job) return false;

        $started = hrtime(true);
        try {
            // The key stays the same on every attempt, so the destination can recognise a repeat.
            $response = $this->destination->send(
                $job['destination_url'], $this->secrets->decrypt($job['secret_encrypted']),
                "nexus-{$job['id']}", json_decode($job['mapped_payload'], true),
            );
        } catch (\Throwable $error) {
            error_log("Transaction {$job['id']}: {$error->getMessage()}");
            $response = ['status' => 0, 'body' => '', 'error' => 'The request could not be sent.'];
        }
        $this->finish($job, $response, intdiv(hrtime(true) - $started, 1_000_000), $now);
        return true;
    }

    /** One UPDATE finds and locks the job, so two workers can never take the same one. */
    private function claim(int $now): ?array
    {
        $claimed = $this->db->one(
            "UPDATE transactions SET status = 'processing', attempts = attempts + 1, locked_at = :now, updated_at = :now
             WHERE id = (
               SELECT t.id FROM transactions t JOIN integrations i ON i.id = t.integration_id
               WHERE i.status = 'active' AND (
                 (t.status IN ('queued', 'retrying') AND t.run_at <= :now)
                 OR (t.status = 'processing' AND t.locked_at < :stale) -- its worker stopped halfway
               )
               ORDER BY t.run_at, t.id LIMIT 1
             ) RETURNING id",
            ['now' => $now, 'stale' => $now - self::STALE_SECONDS],
        );
        if (!$claimed) return null;
        return $this->db->one(
            'SELECT t.id, t.organization_id, t.reference, t.attempts, t.mapped_payload, i.destination_url, i.secret_encrypted
             FROM transactions t JOIN integrations i ON i.id = t.integration_id WHERE t.id = ?',
            [$claimed['id']],
        );
    }

    private function finish(array $job, array $response, int $milliseconds, int $now): void
    {
        $status = $response['status'];
        $body = json_decode($response['body'], true);
        $success = $status >= 200 && $status < 300 && is_array($body) && isset($body['id']);
        // Repeat only problems that may go away. A 400 would fail again every time.
        $temporary = $status === 0 || $status === 408 || $status === 429 || $status >= 500;
        $error = $success ? null : ($status === 0 ? "No response: {$response['error']}" : "The destination returned HTTP $status.");

        $this->db->transaction(function () use ($job, $body, $status, $milliseconds, $now, $success, $temporary, $error) {
            $retry = !$success && $temporary && $job['attempts'] < self::MAX_ATTEMPTS;
            $runAt = $retry ? $now + self::delay($job['attempts']) : null;
            $changed = $this->db->execute(
                "UPDATE transactions SET status = ?, run_at = ?, locked_at = NULL, last_error = ?, destination_id = ?, updated_at = ?
                 WHERE id = ? AND status = 'processing' AND attempts = ?",
                [$success ? 'completed' : ($retry ? 'retrying' : 'failed'), $runAt, $error, $success ? (string) $body['id'] : null, $now, $job['id'], $job['attempts']],
            );
            if (!$changed) return; // another worker took over, so its result counts, not ours

            $this->transactions->log($job['id'], $success ? 'delivered' : 'attempt_failed', array_filter([
                'attempt' => $job['attempts'], 'http_status' => $status, 'duration_ms' => $milliseconds, 'error' => $error,
                'retry_in_seconds' => $retry ? $runAt - $now : null, 'already_existed' => $success && ($body['duplicate'] ?? false) ? true : null,
            ], fn ($v) => $v !== null));
            if (!$success && !$retry) {
                $this->db->insert('notifications', [
                    'organization_id' => $job['organization_id'], 'transaction_id' => $job['id'], 'created_at' => $now,
                    'message' => "{$job['reference']} failed after {$job['attempts']} " . ($job['attempts'] === 1 ? 'attempt' : 'attempts') . ". $error",
                ]);
                $this->transactions->log($job['id'], 'administrator_notified', []);
            }
        });
    }

    /** 2, 4, 8 seconds, plus a random extra so many failures do not all retry together. */
    public static function delay(int $attempt): int
    {
        return min(300, self::BASE_SECONDS * 2 ** ($attempt - 1)) + random_int(0, self::BASE_SECONDS);
    }
}
