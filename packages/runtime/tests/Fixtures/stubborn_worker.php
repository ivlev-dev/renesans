<?php

declare(strict_types=1);

$log = $argv[1] ?? '';
pcntl_signal(SIGTERM, SIG_IGN);
pcntl_signal(SIGINT, SIG_IGN);

if ($log !== '') {
    file_put_contents($log, (string) getmypid() . "\n", FILE_APPEND | LOCK_EX);
}

while (true) {
    usleep(100000);
}
