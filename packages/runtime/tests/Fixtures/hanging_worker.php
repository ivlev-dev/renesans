<?php

declare(strict_types=1);

$log = $argv[1] ?? '';

if ($log !== '') {
    file_put_contents($log, (string) getmypid() . "\n", FILE_APPEND | LOCK_EX);
}

for (;;) {
    usleep(100000);
}
