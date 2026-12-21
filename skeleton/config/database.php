<?php

declare(strict_types=1);

$connection = strtolower(trim($env?->get('DB_CONNECTION', 'sqlite') ?? 'sqlite'));
$driver = match ($connection) {
    'postgres', 'postgresql', 'pgsql' => 'pgsql',
    'mysql', 'mariadb' => 'mysql',
    default => 'sqlite',
};
$database = $env?->get('DB_DATABASE');
$database = $database !== null && trim($database) !== '' ? trim($database) : null;
$host = $env?->get('DB_HOST', '127.0.0.1') ?? '127.0.0.1';
$username = $env?->get('DB_USERNAME', 'renesans') ?? 'renesans';
$password = $env?->get('DB_PASSWORD', '') ?? '';

$connections = [
    'sqlite' => [
        'driver' => 'sqlite',
        'database' => $database ?? dirname(__DIR__) . '/storage/database.sqlite',
        'busy_timeout' => 5000,
        'foreign_keys' => true,
        'pool' => [
            'max_connections' => 4,
        ],
    ],
    'pgsql' => [
        'driver' => 'pgsql',
        'host' => $host,
        'port' => $env?->int('DB_PORT', 5432) ?? 5432,
        'database' => $database ?? 'renesans',
        'username' => $username,
        'password' => $password,
        'application_name' => 'renesans-skeleton',
        'connect_timeout' => 5.0,
        'request_timeout' => 30.0,
        'pool' => [
            'max_connections' => 4,
        ],
    ],
    'mysql' => [
        'driver' => 'mysql',
        'host' => $host,
        'port' => $env?->int('DB_PORT', 3306) ?? 3306,
        'database' => $database ?? 'renesans',
        'username' => $username,
        'password' => $password,
        'connect_timeout' => 5.0,
        'request_timeout' => 30.0,
        'pool' => [
            'max_connections' => 4,
        ],
    ],
];

return [
    'default' => $driver,
    'connections' => $connections,
];
