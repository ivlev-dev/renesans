<?php

declare(strict_types=1);

$log = $argv[1] ?? '';
$blob = str_repeat('x', 40 * 1024 * 1024);

if ($log !== '') {
    file_put_contents($log, (string) getmypid() . "\n", FILE_APPEND | LOCK_EX);
}

$readyFile = getenv('RENESANS_READY_FILE');

if (is_string($readyFile) && $readyFile !== '') {
    file_put_contents($readyFile, 'READY');
}

for (;;) {
    usleep(100000);

    if (isset($argv[99])) {
        echo strlen($blob);
    }
}
