<?php
// A pretend finance system, for the demo only. It can fail on purpose.
declare(strict_types=1);

$file = (getenv('NEXUS_STORAGE') ?: dirname(__DIR__) . '/storage') . '/simulator.json';
$state = is_file($file) ? json_decode(file_get_contents($file), true) : ['mode' => 'normal', 'invoices' => []];
$save = function () use ($file, &$state): void {
    file_put_contents($file, json_encode($state), LOCK_EX);
};
$reply = function (int $status, array $body): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
};

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer simulator-demo-key') return $reply(401, ['error' => 'Wrong key.']);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$input = json_decode(file_get_contents('php://input'), true) ?? [];
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

if ($path === '/control') {
    if ($post) {
        if (!in_array($input['mode'] ?? '', ['normal', 'error', 'save_then_error', 'refuse'], true)) return $reply(422, ['error' => 'Unknown mode.']);
        $state['mode'] = $input['mode'];
        $save();
    }
    return $reply(200, ['mode' => $state['mode'], 'invoices' => array_values($state['invoices'])]);
}
if ($path !== '/invoices') return $reply(404, ['error' => 'Not found.']);
if (!$post) return $reply(200, ['ok' => true]);
if ($state['mode'] === 'error') return $reply(500, ['error' => 'Finance system is down.']);
if ($state['mode'] === 'refuse') return $reply(400, ['error' => 'Finance system refused the invoice.']);

$key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
$duplicate = isset($state['invoices'][$key]);
if (!$duplicate) {
    $state['invoices'][$key] = ['id' => 'FIN-' . (1001 + count($state['invoices'])), 'invoice_number' => $input['invoice_number'] ?? '', 'amount' => $input['amount'] ?? ''];
    $save();
}
// The hardest case: the invoice was saved, but the caller is told it failed.
if ($state['mode'] === 'save_then_error') return $reply(500, ['error' => 'Connection lost after saving.']);
$reply($duplicate ? 200 : 201, ['id' => $state['invoices'][$key]['id'], 'duplicate' => $duplicate]);
