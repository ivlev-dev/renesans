<?php

declare(strict_types=1);

$connection = $env?->get('DB_CONNECTION', 'sqlite') ?? 'sqlite';
$database = $env?->get('DB_DATABASE');

if ($database === null || trim($database) === '') {
    $database = dirname(__DIR__) . '/storage/database.sqlite';
}

return [
    'default' => $connection,
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => $database,
            'busy_timeout' => 5000,
            'foreign_keys' => true,
            'pool' => [
                'max_connections' => 4,
            ],
        ],
    ],
];
