<?php
declare(strict_types=1);

namespace Nexus;

/** Turns HTTP requests into service calls. Business rules live in the services, not here. */
final class Api
{
    private const COOKIE = 'nexus_session';

    public function __construct(private readonly App $app) {}

    /** @return array{0: int, 1: mixed} status and JSON body */
    public function handle(string $method, string $path, array $query, ?array $body, string $token, string $inboundKey): array
    {
        $body ??= [];
        if ("$method $path" === 'POST /auth/login') {
            [$new, $user] = $this->app->auth->login(self::text($body, 'email'), self::text($body, 'password'));
            $this->setCookie($new, 0);
            return [200, ['data' => $user]];
        }
        if ($method === 'POST' && preg_match('#^/inbound/(\d+)$#', $path, $m)) {
            $integration = $this->app->integrations->findByInboundKey((int) $m[1], $inboundKey);
            $result = $this->app->transactions->receive($integration, $body);
            return [$result['duplicate'] ? 200 : 202, ['data' => $result]];
        }

        $user = $this->app->auth->userFor($token) ?? throw new ApiError(401, 'not_signed_in', 'Sign in first.');
        $organization = $user['organization_id'];
        $page = max(1, min(10_000, (int) ($query['page'] ?? 1)));
        $id = preg_match('#/(\d+)(?:/|$)#', $path, $m) ? (int) $m[1] : 0;
        $route = "$method " . preg_replace('#/\d+(?=/|$)#', '/{id}', $path);
        $need = fn (string $permission) => Auth::allow($user, $permission);

        switch ($route) {
            case 'GET /me':
                return [200, ['data' => $user]];
            case 'POST /auth/logout':
                $this->app->auth->logout($token);
                $this->setCookie('', 1);
                return [200, ['data' => null]];
            case 'GET /dashboard':
                return [200, ['data' => $this->app->transactions->dashboard($organization)]];
            case 'GET /integrations':
                return [200, ['data' => $this->app->integrations->list($organization)]];
            case 'POST /integrations':
                $need('configure');
                return [201, ['data' => $this->app->integrations->create($user, $body)]];
            case 'PUT /integrations/{id}/status':
                $need('configure');
                $this->app->integrations->setStatus($user, $id, self::text($body, 'status'));
                return [200, ['data' => null]];
            case 'POST /integrations/{id}/test':
                $need('configure');
                return [200, ['data' => $this->testConnection($organization, $id)]];
            case 'POST /integrations/{id}/sync':
                $need('submit');
                $result = $this->app->transactions->receive($this->app->integrations->find($organization, $id), $body, $user);
                return [$result['duplicate'] ? 200 : 202, ['data' => $result]];
            case 'GET /integrations/{id}/mapping':
                return [200, ['data' => $this->app->integrations->mapping($organization, $id)]];
            case 'PUT /integrations/{id}/mapping':
                $need('configure');
                return [200, ['data' => ['version' => $this->app->integrations->saveMapping($user, $id, $body['fields'] ?? null)]]];
            case 'GET /transactions':
                return [200, $this->app->transactions->list($organization, $page, isset($query['status']) && is_string($query['status']) && $query['status'] !== '' ? $query['status'] : null)];
            case 'GET /transactions/{id}':
                return [200, ['data' => $this->app->transactions->get($organization, $id)]];
            case 'POST /transactions/{id}/retry':
                $need('retry');
                $this->app->transactions->retry($user, $id);
                return [200, ['data' => null]];
            case 'GET /approvals':
                return [200, ['data' => in_array('approve', $user['permissions'], true) ? $this->app->approvals->pending($user) : []]];
            case 'POST /approvals/{id}/approve':
            case 'POST /approvals/{id}/reject':
                $need('approve');
                $this->app->approvals->decide($user, $id, str_ends_with($route, 'approve'), self::text($body, 'comment', false));
                return [200, ['data' => null]];
            case 'GET /audit-logs':
                $need('audit');
                return [200, $this->app->audit->list($organization, $page)];
            case 'GET /demo/destination':
            case 'PUT /demo/destination':
                $need('configure');
                return [200, ['data' => $this->simulator($method === 'PUT' ? self::text($body, 'mode') : null)]];
        }
        throw ApiError::notFound();
    }

    private function testConnection(int $organization, int $id): array
    {
        $integration = $this->app->integrations->find($organization, $id);
        $response = (new HttpDestination())->request($integration['destination_url'], $this->app->secrets->decrypt($integration['secret_encrypted']));
        return ['ok' => $response['status'] >= 200 && $response['status'] < 300, 'http_status' => $response['status']];
    }

    /** Controls the simulated finance system that comes with the demo. */
    private function simulator(?string $mode): array
    {
        $response = (new HttpDestination())->request($this->app->config['simulator_url'] . '/control', 'simulator-demo-key', [], $mode === null ? null : json_encode(['mode' => $mode]));
        if ($response['status'] !== 200) throw new ApiError(502, 'simulator_unavailable', 'The simulated finance system did not accept that.');
        return json_decode($response['body'], true);
    }

    private static function text(array $body, string $field, bool $required = true): string
    {
        $value = $body[$field] ?? '';
        if (!is_string($value) || ($required && trim($value) === '')) throw new ApiError(422, 'validation_failed', "Enter the $field.", [$field => 'Required.']);
        return $value;
    }

    private function setCookie(string $value, int $expires): void
    {
        if (PHP_SAPI === 'cli') return;
        setcookie(self::COOKIE, $value, ['expires' => $expires, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => ($_SERVER['HTTPS'] ?? 'off') !== 'off']);
    }
}
