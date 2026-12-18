<?php

declare(strict_types=1);

return [
    'paths' => [
        dirname(__DIR__) . '/migrations',
    ],
    'table' => $env?->get('MIGRATIONS_TABLE', 'migrations') ?? 'migrations',
    'lock_key' => 'renesans_migrations',
];
