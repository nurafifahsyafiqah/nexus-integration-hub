<?php
declare(strict_types=1);

namespace Nexus;

final class Integrations
{
    private const DEFAULT_FIELDS = [
        ['source_field' => 'invoiceNo', 'destination_field' => 'invoice_number', 'data_type' => 'string', 'required' => true, 'transformation' => 'uppercase'],
        ['source_field' => 'customer.name', 'destination_field' => 'customer_name', 'data_type' => 'string', 'required' => true, 'transformation' => 'trim'],
        ['source_field' => 'totalAmount', 'destination_field' => 'amount', 'data_type' => 'money', 'required' => true],
        ['source_field' => 'currency', 'destination_field' => 'currency', 'data_type' => 'string', 'required' => true, 'default_value' => 'MYR', 'transformation' => 'uppercase'],
        ['source_field' => 'invoiceDate', 'destination_field' => 'invoice_date', 'data_type' => 'date', 'required' => true],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly Secrets $secrets,
        private readonly Audit $audit,
        private readonly array $allowedHosts,
    ) {}

    public function list(int $organizationId): array
    {
        return $this->db->all(
            'SELECT i.id, i.name, i.source_type, i.destination_type, i.destination_url, i.status, m.version AS mapping_version
             FROM integrations i JOIN mapping_configs m ON m.integration_id = i.id AND m.status = \'active\'
             WHERE i.organization_id = ? ORDER BY i.id',
            [$organizationId],
        );
    }

    /** Every lookup needs the organisation. Another company's id gives "not found". */
    public function find(int $organizationId, int $id): array
    {
        return $this->db->one('SELECT * FROM integrations WHERE id = ? AND organization_id = ?', [$id, $organizationId]) ?? throw ApiError::notFound();
    }

    public function findByInboundKey(int $id, string $key): array
    {
        return $this->db->one('SELECT * FROM integrations WHERE id = ? AND inbound_key_hash = ?', [$id, hash('sha256', $key)])
            ?? throw new ApiError(401, 'invalid_key', 'The API key is not valid for this integration.');
    }

    /** Returns the inbound key once. Only its hash is stored. */
    public function create(array $user, array $input): array
    {
        $errors = [];
        foreach (['name', 'source_type', 'destination_type', 'destination_url', 'secret'] as $field) {
            if (!is_string($input[$field] ?? null) || trim($input[$field]) === '' || strlen($input[$field]) > 200) $errors[$field] = 'Enter 1 to 200 characters.';
        }
        if (!isset($errors['destination_url']) && !$this->hostAllowed($input['destination_url'])) $errors['destination_url'] = 'This host is not on the allowed list.';
        if ($errors) throw new ApiError(422, 'validation_failed', 'Some fields need attention.', $errors);

        $key = 'nx_' . bin2hex(random_bytes(24));
        $id = $this->db->transaction(function () use ($user, $input, $key) {
            $id = $this->db->insert('integrations', [
                'organization_id' => $user['organization_id'], 'name' => trim($input['name']),
                'source_type' => trim($input['source_type']), 'destination_type' => trim($input['destination_type']),
                'destination_url' => trim($input['destination_url']),
                'secret_encrypted' => $this->secrets->encrypt($input['secret']), 'inbound_key_hash' => hash('sha256', $key),
            ]);
            $this->insertMapping($id, 1, self::DEFAULT_FIELDS);
            foreach ([[1, 'manager'], [2, 'director']] as [$sequence, $role]) {
                $this->db->insert('approval_steps', ['integration_id' => $id, 'sequence' => $sequence, 'approver_role' => $role, 'above_cents' => 10_000_00]);
            }
            $this->audit->record($user['organization_id'], $user['id'], 'integration.created', ['integration' => trim($input['name'])]);
            return $id;
        });
        return ['id' => $id, 'inbound_key' => $key];
    }

    public function setStatus(array $user, int $id, string $status): void
    {
        if (!in_array($status, ['active', 'disabled'], true)) throw new ApiError(422, 'validation_failed', 'Status must be active or disabled.');
        $this->db->transaction(function () use ($user, $id, $status) {
            $before = $this->find($user['organization_id'], $id);
            $this->db->execute('UPDATE integrations SET status = ? WHERE id = ?', [$status, $id]);
            $this->audit->record($user['organization_id'], $user['id'], 'integration.status_changed', ['integration' => $before['name'], 'before' => $before['status'], 'after' => $status]);
        });
    }

    public function activeMapping(int $integrationId): array
    {
        $config = $this->db->one("SELECT id, version FROM mapping_configs WHERE integration_id = ? AND status = 'active'", [$integrationId]);
        return $config + ['fields' => $this->db->all(
            'SELECT source_field, destination_field, data_type, required, default_value, transformation FROM mapping_fields WHERE mapping_config_id = ? ORDER BY id',
            [$config['id']],
        )];
    }

    public function mapping(int $organizationId, int $id): array
    {
        $this->find($organizationId, $id);
        return $this->activeMapping($id) + ['history' => $this->db->all('SELECT version, status, created_at FROM mapping_configs WHERE integration_id = ? ORDER BY version DESC', [$id])];
    }

    /** Never edits a version. Old transactions keep pointing at the mapping they used. */
    public function saveMapping(array $user, int $id, mixed $fields): int
    {
        $fields = self::validateFields($fields);
        return $this->db->transaction(function () use ($user, $id, $fields) {
            $integration = $this->find($user['organization_id'], $id);
            $before = $this->activeMapping($id);
            $version = $before['version'] + 1;
            $this->db->execute("UPDATE mapping_configs SET status = 'archived' WHERE id = ?", [$before['id']]);
            $this->insertMapping($id, $version, $fields);
            $this->audit->record($user['organization_id'], $user['id'], 'mapping.version_created', [
                'integration' => $integration['name'], 'version' => $version, 'before' => $before['fields'], 'after' => $this->activeMapping($id)['fields'],
            ]);
            return $version;
        });
    }

    private function insertMapping(int $integrationId, int $version, array $fields): void
    {
        $config = $this->db->insert('mapping_configs', ['integration_id' => $integrationId, 'version' => $version, 'status' => 'active', 'created_at' => time()]);
        foreach ($fields as $f) {
            $this->db->insert('mapping_fields', [
                'mapping_config_id' => $config, 'source_field' => $f['source_field'], 'destination_field' => $f['destination_field'],
                'data_type' => $f['data_type'], 'required' => (int) $f['required'],
                'default_value' => $f['default_value'] ?? null, 'transformation' => $f['transformation'] ?? null,
            ]);
        }
    }

    private static function validateFields(mixed $fields): array
    {
        $fail = fn (string $message) => throw new ApiError(422, 'validation_failed', $message);
        if (!is_array($fields) || !array_is_list($fields) || !$fields || count($fields) > 50) $fail('Send between 1 and 50 fields.');
        $types = [];
        foreach ($fields as &$f) {
            if (!is_array($f)) $fail('Each field must be an object.');
            $f['default_value'] = ($f['default_value'] ?? '') === '' ? null : $f['default_value'];
            $f['transformation'] = ($f['transformation'] ?? '') === '' ? null : $f['transformation'];
            $f['required'] = ($f['required'] ?? false) === true || ($f['required'] ?? 0) === 1;
            if (!is_string($f['source_field'] ?? null) || !preg_match('/^\w{1,50}(\.\w{1,50}){0,4}$/', $f['source_field'])) $fail('A source field name is not valid.');
            if (!is_string($f['destination_field'] ?? null) || !preg_match('/^\w{1,50}$/', $f['destination_field'])) $fail('A destination field name is not valid.');
            if (isset($types[$f['destination_field']])) $fail("{$f['destination_field']} is mapped twice.");
            if (!in_array($f['data_type'] ?? null, MappingEngine::TYPES, true)) $fail('A data type is not valid.');
            if ($f['transformation'] !== null && !in_array($f['transformation'], MappingEngine::TRANSFORMATIONS, true)) $fail('A transformation is not valid.');
            if ($f['default_value'] !== null && (!is_string($f['default_value']) || strlen($f['default_value']) > 255)) $fail('A default value is not valid.');
            $types[$f['destination_field']] = $f['required'] ? $f['data_type'] : 'optional';
        }
        // Duplicate checks need the number, and approval rules need the amount.
        if (($types['invoice_number'] ?? '') !== 'string' || ($types['amount'] ?? '') !== 'money') $fail('invoice_number (string) and amount (money) must be mapped and required.');
        return $fields;
    }

    private function hostAllowed(string $url): bool
    {
        $parts = parse_url($url);
        if (!in_array($parts['scheme'] ?? '', ['http', 'https'], true) || isset($parts['user'])) return false;
        return in_array(($parts['host'] ?? '') . (isset($parts['port']) ? ":{$parts['port']}" : ''), $this->allowedHosts, true);
    }
}
