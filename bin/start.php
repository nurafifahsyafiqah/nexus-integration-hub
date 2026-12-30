<?php
// Starts the web app, the worker and the simulated finance system together.
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$root = dirname(__DIR__);
$config = nexus_config();
$storage = dirname($config['database']);
if (in_array('--reset', $argv, true)) {
    foreach (glob("$storage/*") ?: [] as $file) if (basename($file) !== '.gitkeep') unlink($file);
}
if (!is_dir($storage)) mkdir($storage, 0700, true);
if (!is_file($config['database'])) {
    (new Nexus\App($config))->install();
    echo "Created the demo database.\n";
}

$host = getenv('NEXUS_HOST') ?: '127.0.0.1';
$port = getenv('NEXUS_PORT') ?: '8080';
$commands = [
    [PHP_BINARY, '-S', '127.0.0.1:' . (parse_url($config['simulator_url'], PHP_URL_PORT) ?: 8090), "$root/simulator/index.php"],
    [PHP_BINARY, '-S', "$host:$port", "$root/public/index.php"],
    [PHP_BINARY, "$root/bin/worker.php"],
];
$processes = [];
register_shutdown_function(function () use (&$processes) {
    foreach ($processes as $process) proc_terminate($process);
});
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM] as $signal) pcntl_signal($signal, fn () => exit(0));
}
foreach ($commands as $command) {
    $processes[] = proc_open($command, [STDIN, ['file', "$storage/server.log", 'a'], ['file', "$storage/server.log", 'a']], $pipes, $root);
}
sleep(1);
foreach ($processes as $process) {
    if (!proc_get_status($process)['running']) exit("Something could not start. Is the port in use? See $storage/server.log\n");
}
echo "Nexus is running at http://localhost:$port\nPress Ctrl+C to stop.\n";
while (true) {
    sleep(1);
    foreach ($processes as $process) {
        if (!proc_get_status($process)['running']) exit("A part of Nexus stopped. See $storage/server.log\n");
    }
}
