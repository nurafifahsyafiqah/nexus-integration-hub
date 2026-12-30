<?php
declare(strict_types=1);

foreach (['pdo_sqlite', 'curl', 'sodium'] as $extension) {
    if (!extension_loaded($extension)) {
        fwrite(fopen('php://stderr', 'w'), "PHP needs the $extension extension. Turn it on in php.ini, or use Docker.\n");
        exit(1);
    }
}

spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'Nexus\\')) {
        $file = __DIR__ . '/' . substr($class, 6) . '.php';
        if (is_file($file)) require $file;
    }
});

function nexus_config(): array
{
    $storage = getenv('NEXUS_STORAGE') ?: dirname(__DIR__) . '/storage';
    return [
        'database' => "$storage/nexus.sqlite",
        'key_file' => "$storage/secret.key",
        'simulator_url' => getenv('NEXUS_SIMULATOR_URL') ?: 'http://127.0.0.1:8090',
        // Requests may only go to these hosts, so nobody can point an integration at an internal server.
        'allowed_hosts' => explode(',', getenv('NEXUS_ALLOWED_HOSTS') ?: '127.0.0.1:8090'),
    ];
}
