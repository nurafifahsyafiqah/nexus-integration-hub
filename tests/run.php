<?php
// Run with: php tests/run.php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Nexus\{Api, ApiError, App, Destination, MappingEngine, Money, Worker};

function same(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) throw new Exception("$what expected " . json_encode($expected) . ', got ' . json_encode($actual));
}
function fails(int $status, callable $work): ApiError
{
    try {
        $work();
    } catch (ApiError $error) {
        same($status, $error->status, $error->getMessage());
        return $error;
    }
    throw new Exception("expected an error with status $status");
}

/** Plays back fixed statuses and records what it was sent. */
final class FakeDestination implements Destination
{
    public array $calls = [];
    public function __construct(private array $statuses, private readonly ?Closure $during = null) {}
    public function send(string $url, string $secret, string $idempotencyKey, array $payload): array
    {
        $this->calls[] = compact('url', 'secret', 'idempotencyKey', 'payload');
        if ($this->during) ($this->during)();
        $status = array_shift($this->statuses) ?? 201;
        return ['status' => $status, 'body' => $status < 300 && $status > 0 ? '{"id":"FIN-1"}' : '{"error":"x"}', 'error' => $status ? null : 'timed out'];
    }
}

/** One new app with its own database. */
final class World
{
    public App $app;
    public string $folder;
    private array $tokens = [];
    public function __construct()
    {
        $this->folder = sys_get_temp_dir() . '/nexus-' . bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->app = new App(['database' => "$this->folder/t.sqlite", 'key_file' => "$this->folder/k", 'allowed_hosts' => ['finance.test'], 'simulator_url' => 'http://finance.test']);
        $this->app->install();
    }
    public function call(string $email, string $method, string $path, array $body = [], array $query = []): mixed
    {
        $this->tokens[$email] ??= $this->app->auth->login($email, 'demo-password')[0];
        return (new Api($this->app))->handle($method, $path, $query, $body, $this->tokens[$email], '')[1]['data'] ?? null;
    }
    public function send(string $amount = '12,500.00', string $number = 'INV-2026-001', string $as = 'admin@demo.test'): array
    {
        return $this->call($as, 'POST', '/integrations/1/sync', invoice($amount, $number));
    }
    public function status(int $id): string
    {
        return $this->app->transactions->get(1, $id)['status'];
    }
}
function invoice(string $amount = '12,500.00', string $number = 'INV-2026-001'): array
{
    return ['invoiceNo' => $number, 'customer' => ['name' => ' ABC Technology Sdn Bhd '], 'totalAmount' => $amount, 'invoiceDate' => '05/11/2026'];
}

$tests = [
    'money is parsed without floats' => function () {
        foreach (['12,500.00' => '12500.00', '0.1' => '0.10', '007' => '7.00', '0' => '0.00'] as $in => $out) same($out, Money::parse((string) $in));
        same('0.30', Money::parse(0.1 + 0.2));
        foreach (['-5', '1,2', '1.234', 'abc', '', null, []] as $bad) same(null, Money::parse($bad));
        same(1250000, Money::cents('12500.00'));
    },
    'mapping reads nested fields, converts and fills defaults' => function () {
        $world = new World();
        $result = MappingEngine::map($world->app->integrations->activeMapping(1)['fields'], invoice(number: 'inv-1'));
        same([], $result['errors']);
        same(['invoice_number' => 'INV-1', 'customer_name' => 'ABC Technology Sdn Bhd', 'amount' => '12500.00', 'currency' => 'MYR', 'invoice_date' => '2026-11-05'], $result['data']);
    },
    'invalid invoices list every problem' => function () {
        $error = fails(422, fn () => (new World())->call('admin@demo.test', 'POST', '/integrations/1/sync', ['invoiceNo' => 'X', 'totalAmount' => 'lots', 'invoiceDate' => '31/02/2026']));
        same(['customer.name', 'totalAmount', 'invoiceDate'], array_keys($error->fields));
    },
    'the approval limit is above RM 10,000, not at it' => function () {
        $world = new World();
        same('queued', $world->send('10,000.00', 'A')['status']);
        same('pending_approval', $world->send('10,000.01', 'B')['status']);
    },
    'manager then director approve before anything is sent' => function () {
        $world = new World();
        $id = $world->send()['id'];
        $destination = new FakeDestination([]);
        same(false, $world->app->worker($destination)->runOnce());
        same([], $world->call('director@demo.test', 'GET', '/approvals'));
        fails(403, fn () => $world->call('director@demo.test', 'POST', '/approvals/1/approve'));
        fails(409, fn () => $world->call('director@demo.test', 'POST', '/approvals/2/approve'));
        $world->call('manager@demo.test', 'POST', '/approvals/1/approve');
        fails(409, fn () => $world->call('manager@demo.test', 'POST', '/approvals/1/approve'));
        same('pending_approval', $world->status($id));
        $world->call('director@demo.test', 'POST', '/approvals/2/approve');
        same('queued', $world->status($id));
        same(true, $world->app->worker($destination)->runOnce());
        same('completed', $world->status($id));
        same('simulator-demo-key', $destination->calls[0]['secret']);
    },
    'people cannot approve their own invoice' => function () {
        $world = new World();
        $world->send(as: 'manager@demo.test');
        same([], $world->call('manager@demo.test', 'GET', '/approvals'));
        same('own_request', fails(403, fn () => $world->call('manager@demo.test', 'POST', '/approvals/1/approve'))->errorCode);
    },
    'rejecting needs a reason and stops the invoice' => function () {
        $world = new World();
        $id = $world->send()['id'];
        fails(422, fn () => $world->call('manager@demo.test', 'POST', '/approvals/1/reject'));
        $world->call('manager@demo.test', 'POST', '/approvals/1/reject', ['comment' => 'Wrong customer']);
        same('rejected', $world->status($id));
        same(false, $world->app->worker(new FakeDestination([]))->runOnce());
        fails(409, fn () => $world->call('director@demo.test', 'POST', '/approvals/2/approve'));
    },
    'HTTP 500 is retried with growing delays, then recovers' => function () {
        $world = new World();
        $id = $world->send('500')['id'];
        $destination = new FakeDestination([500, 0, 201]);
        $worker = $world->app->worker($destination);
        $now = time();
        same(true, $worker->runOnce($now));
        same('retrying', $world->status($id));
        same(false, $worker->runOnce($now + 1), 'too early');
        same(true, $worker->runOnce($now + 4));
        same(true, $worker->runOnce($now + 10));
        same('completed', $world->status($id));
        same(1, count(array_unique(array_column($destination->calls, 'idempotencyKey'))), 'same key every time');
        foreach ([1 => 2, 2 => 4, 3 => 8] as $attempt => $base) {
            $delay = Worker::delay($attempt);
            same(true, $delay >= $base && $delay <= $base + 2);
        }
    },
    'after the last attempt it fails, notifies and can be retried by hand' => function () {
        $world = new World();
        $id = $world->send('500')['id'];
        $worker = $world->app->worker(new FakeDestination([500, 500, 500, 500, 201]));
        for ($i = 0; $i < 4; $i++) same(true, $worker->runOnce(time() + $i * 100));
        same('failed', $world->status($id));
        same(false, $worker->runOnce(time() + 9999));
        $dashboard = $world->call('admin@demo.test', 'GET', '/dashboard');
        same(1, count($dashboard['notifications']));
        same(0.0, $dashboard['success_rate']);
        fails(403, fn () => $world->call('viewer@demo.test', 'POST', "/transactions/$id/retry"));
        $world->call('admin@demo.test', 'POST', "/transactions/$id/retry");
        same(true, $worker->runOnce());
        same('completed', $world->status($id));
        fails(409, fn () => $world->call('admin@demo.test', 'POST', "/transactions/$id/retry"));
    },
    'HTTP 400 is not retried' => function () {
        $world = new World();
        $id = $world->send('500')['id'];
        $world->app->worker(new FakeDestination([400]))->runOnce();
        same('failed', $world->status($id));
    },
    'the same invoice twice makes one transaction' => function () {
        $world = new World();
        $first = $world->send('500');
        $reordered = array_reverse(invoice('500'), true);
        $second = $world->call('admin@demo.test', 'POST', '/integrations/1/sync', $reordered);
        same([$first['id'], true], [$second['id'], $second['duplicate']]);
        same('reference_conflict', fails(409, fn () => $world->send('501'))->errorCode);
    },
    'two workers never take the same transaction' => function () {
        $world = new World();
        $world->send('500');
        $second = null;
        $other = new App($world->app->config);
        $during = function () use (&$second, $other) { $second = $other->worker(new FakeDestination([]))->runOnce(); };
        $world->app->worker(new FakeDestination([], $during))->runOnce();
        same(false, $second);
    },
    'a crashed worker is replaced, and its late result is ignored' => function () {
        $world = new World();
        $id = $world->send('500')['id'];
        $now = time();
        $other = new App($world->app->config);
        $takeOver = fn () => $other->worker(new FakeDestination([201]))->runOnce($now + 61);
        $world->app->worker(new FakeDestination([500], $takeOver))->runOnce($now);
        same('completed', $world->status($id));
    },
    'one company cannot see or change another company\'s records' => function () {
        $world = new World();
        $id = $world->send()['id'];
        $other = 'admin@other.test';
        foreach ([['GET', "/transactions/$id"], ['POST', "/transactions/$id/retry"], ['GET', '/integrations/1/mapping'], ['PUT', '/integrations/1/status'], ['POST', '/integrations/1/test'], ['POST', '/integrations/1/sync']] as [$method, $path]) {
            fails(404, fn () => $world->call($other, $method, $path, ['status' => 'disabled'] + invoice()));
        }
        fails(404, fn () => $world->call('manager@other.test', 'POST', '/approvals/1/approve'));
        same([], $world->call($other, 'GET', '/transactions'));
        same([], $world->call('manager@other.test', 'GET', '/approvals'));
        same(0, $world->call($other, 'GET', '/dashboard')['counts']['pending_approval']);
        foreach ($world->call($other, 'GET', '/audit-logs') as $entry) same('integration.created', $entry['action']);
    },
    'mapping changes make a new version and keep the old one' => function () {
        $world = new World();
        $old = $world->send('500', 'A')['id'];
        $fields = $world->call('admin@demo.test', 'GET', '/integrations/1/mapping')['fields'];
        $fields[1]['transformation'] = 'uppercase';
        same(2, $world->call('admin@demo.test', 'PUT', '/integrations/1/mapping', ['fields' => $fields])['version']);
        $new = $world->send('500', 'B')['id'];
        same([1, 2], [$world->app->transactions->get(1, $old)['mapping_version'], $world->app->transactions->get(1, $new)['mapping_version']]);
        same('ABC TECHNOLOGY SDN BHD', $world->app->transactions->get(1, $new)['mapped_payload']['customer_name']);
        unset($fields[2]);
        fails(422, fn () => $world->call('admin@demo.test', 'PUT', '/integrations/1/mapping', ['fields' => array_values($fields)]));
        fails(403, fn () => $world->call('manager@demo.test', 'PUT', '/integrations/1/mapping', ['fields' => $fields]));
    },
    'secrets are encrypted, keys are hashed and hosts are limited' => function () {
        $world = new World();
        $input = ['name' => 'N', 'source_type' => 'A', 'destination_type' => 'B', 'destination_url' => 'http://finance.test/x', 'secret' => 'top-secret'];
        $made = $world->call('admin@demo.test', 'POST', '/integrations', $input);
        $row = $world->app->integrations->find(1, $made['id']);
        same(false, str_contains(json_encode($row), 'top-secret') || str_contains(json_encode($row), $made['inbound_key']));
        same('top-secret', $world->app->secrets->decrypt($row['secret_encrypted']));
        foreach (['http://169.254.169.254/', 'file:///etc/passwd', 'http://finance.test@evil.test/', 'http://finance.test:81/'] as $url) {
            fails(422, fn () => $world->call('admin@demo.test', 'POST', '/integrations', ['destination_url' => $url] + $input));
        }
        $api = new Api($world->app);
        same(202, $api->handle('POST', "/inbound/{$made['id']}", [], invoice('500'), '', $made['inbound_key'])[0]);
        same(200, $api->handle('POST', "/inbound/{$made['id']}", [], invoice('500'), '', $made['inbound_key'])[0]);
        fails(401, fn () => $api->handle('POST', '/inbound/1', [], invoice('500'), '', $made['inbound_key']));
    },
    'a disabled integration accepts and sends nothing' => function () {
        $world = new World();
        $world->send('500', 'A');
        $world->call('admin@demo.test', 'PUT', '/integrations/1/status', ['status' => 'disabled']);
        fails(409, fn () => $world->send('500', 'B'));
        same(false, $world->app->worker(new FakeDestination([]))->runOnce());
    },
    'over real HTTP: finance saves, then errors, and no duplicate is made' => function () {
        $world = new World();
        $port = random_int(20000, 40000);
        $log = ['file', "$world->folder/log", 'a'];
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", dirname(__DIR__) . '/simulator/index.php'], [['pipe', 'r'], $log, $log], $pipes, null, ['NEXUS_STORAGE' => $world->folder, 'SystemRoot' => getenv('SystemRoot') ?: '']);
        try {
            $http = new Nexus\HttpDestination();
            $control = function (?string $mode) use ($http, $port) {
                $response = $http->request("http://127.0.0.1:$port/control", 'simulator-demo-key', [], $mode ? json_encode(['mode' => $mode]) : null);
                return json_decode($response['body'], true);
            };
            for ($i = 0; $i < 50 && $control(null) === null; $i++) usleep(100_000);
            same('save_then_error', $control('save_then_error')['mode']);
            $world->app->db->execute('UPDATE integrations SET destination_url = ?', ["http://127.0.0.1:$port/invoices"]);
            $id = $world->send('500')['id'];
            $world->app->worker($http)->runOnce();
            same('retrying', $world->status($id));
            $control('normal');
            $world->app->worker($http)->runOnce(time() + 10);
            same('completed', $world->status($id));
            same(1, count($control(null)['invoices']));
        } finally {
            proc_terminate($server);
        }
    },
    'login is limited and sessions are required' => function () {
        $world = new World();
        fails(401, fn () => (new Api($world->app))->handle('GET', '/dashboard', [], null, 'wrong', ''));
        for ($i = 0; $i < 5; $i++) fails(401, fn () => $world->app->auth->login('viewer@demo.test', 'no'));
        fails(429, fn () => $world->app->auth->login('viewer@demo.test', 'demo-password'));
    },
];

$failed = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "ok      $name\n";
    } catch (Throwable $error) {
        $failed++;
        echo "FAILED  $name\n        {$error->getMessage()} ({$error->getFile()}:{$error->getLine()})\n";
    }
}
foreach (glob(sys_get_temp_dir() . '/nexus-*', GLOB_ONLYDIR) as $folder) {
    array_map('unlink', glob("$folder/*"));
    rmdir($folder);
}
echo "\n" . (count($tests) - $failed) . ' passed, ' . $failed . " failed\n";
exit($failed ? 1 : 0);
