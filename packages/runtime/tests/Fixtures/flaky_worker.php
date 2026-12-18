<?php

declare(strict_types=1);

$log = $argv[1] ?? '';
$existing = is_file($log) ? file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
$count = is_array($existing) ? count($existing) : 0;

if ($log !== '') {
    file_put_contents($log, (string) getmypid() . "\n", FILE_APPEND | LOCK_EX);
}

if ($count === 0) {
    exit(1);
}

while (true) {
    usleep(100000);
}
