<?php

declare(strict_types=1);

pcntl_signal(SIGTERM, SIG_IGN);
pcntl_signal(SIGINT, SIG_IGN);

$log = $argv[1] ?? '';

if ($log !== '') {
    file_put_contents($log, (string) getmypid() . "\n", FILE_APPEND | LOCK_EX);
}

$child = pcntl_fork();

if ($child === 0) {
    pcntl_signal(SIGTERM, SIG_IGN);
    pcntl_signal(SIGINT, SIG_IGN);

    if ($log !== '') {
        file_put_contents($log, (string) getmypid() . "\n", FILE_APPEND | LOCK_EX);
    }

    for (;;) {
        usleep(100000);
    }
}

for (;;) {
    usleep(100000);
}
