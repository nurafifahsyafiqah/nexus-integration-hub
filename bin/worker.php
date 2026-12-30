<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$worker = (new Nexus\App(nexus_config()))->worker();
while (true) {
    try {
        if ($worker->runOnce()) continue;
    } catch (Throwable $error) {
        error_log((string) $error); // for example a locked database: wait, then carry on
    }
    usleep(500_000);
}
