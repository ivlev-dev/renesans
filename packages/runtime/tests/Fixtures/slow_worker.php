<?php

declare(strict_types=1);

$log = $argv[1] ?? '';
$delay = (float) ($argv[2] ?? '0.3');

if ($log !== '') {
    file_put_contents($log, (string) getmypid() . "\n", FILE_APPEND | LOCK_EX);
}

usleep((int) ($delay * 1_000_000));
$readyFile = getenv('RENESANS_READY_FILE');

if (is_string($readyFile) && $readyFile !== '') {
    file_put_contents($readyFile, 'READY');
}

for (;;) {
    usleep(100000);
}
