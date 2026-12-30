<?php
declare(strict_types=1);

namespace Nexus;

final class Audit
{
    public function __construct(private readonly Database $db) {}

    public function record(int $organizationId, ?int $userId, string $action, array $changes): void
    {
        $this->db->insert('audit_logs', [
            'organization_id' => $organizationId, 'user_id' => $userId, 'action' => $action,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR), 'created_at' => time(),
        ]);
    }

    public function list(int $organizationId, int $page): array
    {
        $rows = $this->db->all(
            'SELECT a.id, a.action, a.changes, a.created_at, u.name AS user FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
             WHERE a.organization_id = ? ORDER BY a.id DESC LIMIT 21 OFFSET ?',
            [$organizationId, ($page - 1) * 20],
        );
        $more = count($rows) > 20;
        return ['data' => array_map(fn ($r) => ['changes' => json_decode($r['changes'], true)] + $r, array_slice($rows, 0, 20)), 'page' => $page, 'has_more' => $more];
    }
}
