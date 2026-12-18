<?php

declare(strict_types=1);

$log = $argv[1] ?? '';
$blob = str_repeat('x', 40 * 1024 * 1024);

if ($log !== '') {
    file_put_contents($log, (string) getmypid() . "\n", FILE_APPEND | LOCK_EX);
}

while (true) {
    usleep(100000);

    if (isset($argv[99])) {
        echo strlen($blob);
    }
}
