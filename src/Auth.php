<?php
declare(strict_types=1);

namespace Nexus;

final class Auth
{
    private const SESSION_SECONDS = 8 * 3600;
    private const MAX_FAILURES = 5;
    private const FAILURE_WINDOW = 900;

    private const PERMISSIONS = [
        'admin' => ['view', 'submit', 'retry', 'configure', 'audit'],
        'manager' => ['view', 'submit', 'approve'],
        'director' => ['view', 'approve', 'audit'],
        'viewer' => ['view'],
    ];

    public function __construct(private readonly Database $db) {}

    /** @return array{0: string, 1: array} the session token and the user */
    public function login(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $recent = $this->db->one('SELECT COUNT(*) AS n FROM login_failures WHERE email = ? AND failed_at > ?', [$email, time() - self::FAILURE_WINDOW]);
        if ($recent['n'] >= self::MAX_FAILURES) {
            throw new ApiError(429, 'too_many_attempts', 'Too many attempts. Try again in 15 minutes.');
        }
        $user = $this->db->one('SELECT * FROM users WHERE email = ?', [$email]);
        // Check a hash even for an unknown email, so timing does not reveal which emails exist.
        $hash = $user['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        if (!password_verify($password, $hash) || !$user) {
            $this->db->insert('login_failures', ['email' => $email, 'failed_at' => time()]);
            throw new ApiError(401, 'invalid_login', 'The email or password is wrong.');
        }
        $this->db->execute('DELETE FROM login_failures WHERE email = ?', [$email]);
        $token = bin2hex(random_bytes(32));
        $this->db->insert('sessions', ['token_hash' => hash('sha256', $token), 'user_id' => $user['id'], 'expires_at' => time() + self::SESSION_SECONDS]);
        return [$token, $this->present($user)];
    }

    public function userFor(string $token): ?array
    {
        $user = $this->db->one(
            'SELECT u.* FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ? AND s.expires_at > ?',
            [hash('sha256', $token), time()],
        );
        return $user ? $this->present($user) : null;
    }

    public function logout(string $token): void
    {
        $this->db->execute('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
    }

    public static function allow(array $user, string $permission): void
    {
        if (!in_array($permission, self::PERMISSIONS[$user['role']], true)) {
            throw new ApiError(403, 'forbidden', 'Your role does not allow this.');
        }
    }

    private function present(array $user): array
    {
        $organization = $this->db->one('SELECT name FROM organizations WHERE id = ?', [$user['organization_id']]);
        return [
            'id' => $user['id'], 'organization_id' => $user['organization_id'], 'organization' => $organization['name'],
            'name' => $user['name'], 'role' => $user['role'], 'permissions' => self::PERMISSIONS[$user['role']],
        ];
    }
}
