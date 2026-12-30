<?php
declare(strict_types=1);

namespace Nexus;

/** Builds the services once and connects them. */
final class App
{
    public readonly Database $db;
    public readonly Secrets $secrets;
    public readonly Auth $auth;
    public readonly Audit $audit;
    public readonly Integrations $integrations;
    public readonly Transactions $transactions;
    public readonly Approvals $approvals;

    public function __construct(public readonly array $config)
    {
        $this->db = new Database($config['database']);
        $this->secrets = Secrets::fromFile($config['key_file']);
        $this->auth = new Auth($this->db);
        $this->audit = new Audit($this->db);
        $this->integrations = new Integrations($this->db, $this->secrets, $this->audit, $config['allowed_hosts']);
        $this->transactions = new Transactions($this->db, $this->integrations, $this->audit);
        $this->approvals = new Approvals($this->db, $this->transactions, $this->audit);
    }

    public function worker(?Destination $destination = null): Worker
    {
        return new Worker($this->db, $this->transactions, $this->secrets, $destination ?? new HttpDestination());
    }

    /** Creates the tables and invented demo data in a new, empty database. */
    public function install(): void
    {
        $this->db->pdo->exec(file_get_contents(dirname(__DIR__) . '/database/schema.sql'));
        $password = password_hash('demo-password', PASSWORD_DEFAULT);
        foreach (['Nexus Demo Sdn Bhd' => 'demo', 'Other Company Demo Sdn Bhd' => 'other'] as $company => $domain) {
            $organization = $this->db->insert('organizations', ['name' => $company]);
            foreach (['admin' => 'Aina Admin', 'manager' => 'Mei Manager', 'director' => 'Devan Director', 'viewer' => 'Vera Viewer'] as $role => $name) {
                $this->db->insert('users', ['organization_id' => $organization, 'name' => $name, 'email' => "$role@$domain.test", 'password_hash' => $password, 'role' => $role]);
            }
            $admin = $this->db->one("SELECT id, organization_id FROM users WHERE organization_id = ? AND role = 'admin'", [$organization]);
            $this->integrations->create($admin, [
                'name' => 'ERP invoices to Finance', 'source_type' => 'Demo ERP', 'destination_type' => 'Demo Finance',
                'destination_url' => $this->config['simulator_url'] . '/invoices', 'secret' => 'simulator-demo-key',
            ]);
        }
    }
}
