<?php

declare(strict_types=1);

$payload = 'ERR ' . str_repeat('x', 70000);

for (;;) {
    fwrite(STDERR, $payload . "\n");

    for (;;) {
        usleep(100000);
    }
}
