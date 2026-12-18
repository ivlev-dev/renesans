<?php

declare(strict_types=1);

namespace Renesans\Database;

final class ConnectionOptions
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        public readonly string $driver,
        public readonly string $host = '127.0.0.1',
        public readonly int $port = 0,
        public readonly string $database = '',
        public readonly string $username = '',
        public readonly string $password = '',
        public readonly array $options = [],
    ) {
        if (trim($driver) === '') {
            throw new \InvalidArgumentException('Database driver must not be empty');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $driver = $config['driver'] ?? null;

        if (!is_string($driver) || trim($driver) === '') {
            throw new \InvalidArgumentException('Database driver is required');
        }

        $host = $config['host'] ?? '127.0.0.1';

        if (!is_string($host)) {
            throw new \InvalidArgumentException('Database host must be a string');
        }

        $port = $config['port'] ?? 0;

        if (!is_int($port)) {
            if (!is_numeric($port)) {
                throw new \InvalidArgumentException('Database port must be an integer');
            }

            $port = (int) $port;
        }

        $database = $config['database'] ?? '';
        $username = $config['username'] ?? $config['user'] ?? '';
        $password = $config['password'] ?? '';

        if (!is_string($database) || !is_string($username) || !is_string($password)) {
            throw new \InvalidArgumentException('Database credentials must be strings');
        }

        $options = $config['options'] ?? [];

        if (!is_array($options)) {
            throw new \InvalidArgumentException('Database options must be an array');
        }

        $known = ['driver', 'host', 'port', 'database', 'username', 'user', 'password', 'options'];

        foreach ($config as $key => $value) {
            if (in_array($key, $known, true)) {
                continue;
            }

            $options[$key] = $value;
        }

        return new self(
            driver: $driver,
            host: $host,
            port: $port,
            database: $database,
            username: $username,
            password: $password,
            options: $options,
        );
    }

    public function getOption(string $key, mixed $default = null): mixed
    {
        return $this->options[$key] ?? $default;
    }
}
