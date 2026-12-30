<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Nexus\Api;
use Nexus\ApiError;
use Nexus\App;

ini_set('display_errors', '0');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$files = ['/' => ['app.html', 'text/html'], '/app.js' => ['app.js', 'text/javascript'], '/style.css' => ['style.css', 'text/css']];
if (isset($files[$path])) {
    header("Content-Type: {$files[$path][1]}; charset=utf-8");
    readfile(__DIR__ . '/' . $files[$path][0]);
    return;
}

try {
    if (!str_starts_with($path, '/api/v1/')) throw ApiError::notFound();
    $body = null;
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        // Requiring JSON also blocks forged form posts from other sites.
        if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) throw new ApiError(415, 'json_required', 'Send JSON.');
        $raw = file_get_contents('php://input', length: 100_001);
        if (strlen($raw) > 100_000) throw new ApiError(413, 'too_large', 'The limit is 100 KB.');
        $body = json_decode($raw, true, 20);
        if (!is_array($body)) throw new ApiError(400, 'invalid_json', 'The request is not valid JSON.');
    }
    $api = new Api(new App(nexus_config()));
    [$status, $result] = $api->handle(
        $_SERVER['REQUEST_METHOD'], substr($path, 7), $_GET, $body,
        is_string($_COOKIE['nexus_session'] ?? null) ? $_COOKIE['nexus_session'] : '', $_SERVER['HTTP_X_API_KEY'] ?? '',
    );
} catch (ApiError $error) {
    $status = $error->status;
    $result = ['error' => array_filter(['code' => $error->errorCode, 'message' => $error->getMessage(), 'fields' => $error->fields])];
} catch (Throwable $error) {
    error_log((string) $error); // details go to the log, not to the caller
    $status = 500;
    $result = ['error' => ['code' => 'server_error', 'message' => 'Something went wrong. Check the server log.']];
}
http_response_code($status);
header('Content-Type: application/json');
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
