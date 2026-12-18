<?php

declare(strict_types=1);

namespace Renesans\MongoDb;

use InvalidArgumentException;

final class MongoClientOptions
{
    public function __construct(
        public readonly string $host = '127.0.0.1',
        public readonly int $port = 27017,
        public readonly string $username = '',
        public readonly string $password = '',
        public readonly string $authSource = 'admin',
        public readonly string $defaultDatabase = 'test',
        public readonly float $connectTimeout = 5.0,
        public readonly float $requestTimeout = 30.0,
        public readonly string $appName = 'renesans-mongodb',
    ) {
        if (\trim($host) === '') {
            throw new InvalidArgumentException('MongoDB host must not be empty');
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('MongoDB port must be in range 1..65535');
        }

        if (\trim($authSource) === '') {
            throw new InvalidArgumentException('MongoDB auth source must not be empty');
        }

        if (\trim($defaultDatabase) === '') {
            throw new InvalidArgumentException('MongoDB default database must not be empty');
        }

        if (\trim($appName) === '') {
            throw new InvalidArgumentException('MongoDB app name must not be empty');
        }

        self::validateTimeout($connectTimeout, 'Connect timeout');
        self::validateTimeout($requestTimeout, 'Request timeout');
    }

    private static function validateTimeout(float $value, string $name): void
    {
        if (!\is_finite($value) || $value <= 0.0) {
            throw new InvalidArgumentException($name . ' must be a finite positive number');
        }
    }
}
