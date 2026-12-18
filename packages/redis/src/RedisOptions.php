<?php

declare(strict_types=1);

namespace Renesans\Redis;

final class RedisOptions
{
    public function __construct(
        public readonly string $host = '127.0.0.1',
        public readonly int $port = 6379,
        public readonly ?string $password = null,
        public readonly ?string $username = null,
        public readonly int $database = 0,
        public readonly float $connectTimeout = 5.0,
        public readonly float $commandTimeout = 30.0,
        public readonly string $clientName = 'renesans-redis',
    ) {
        if ($this->host === '') {
            throw new \InvalidArgumentException('Redis host must not be empty');
        }

        if ($this->port < 1 || $this->port > 65535) {
            throw new \InvalidArgumentException('Redis port must be between 1 and 65535');
        }

        if ($this->database < 0) {
            throw new \InvalidArgumentException('Redis database must not be negative');
        }

        self::validateTimeout($this->connectTimeout, 'Connect timeout');
        self::validateTimeout($this->commandTimeout, 'Command timeout');

        if ($this->clientName === '') {
            throw new \InvalidArgumentException('Redis client name must not be empty');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        return new self(
            host: self::stringValue($config, 'host', '127.0.0.1'),
            port: self::intValue($config, 'port', 6379),
            password: self::nullableStringValue($config, 'password'),
            username: self::nullableStringValue($config, 'username'),
            database: self::intValue($config, 'database', 0),
            connectTimeout: self::floatValue($config, 'connect_timeout', 5.0),
            commandTimeout: self::floatValue($config, 'command_timeout', 30.0),
            clientName: self::stringValue($config, 'client_name', 'renesans-redis'),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringValue(array $config, string $key, string $default): string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        if (!is_string($config[$key])) {
            throw new \InvalidArgumentException(sprintf('Redis option "%s" must be a string', $key));
        }

        return $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function nullableStringValue(array $config, string $key): ?string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null || $config[$key] === '') {
            return null;
        }

        if (!is_string($config[$key])) {
            throw new \InvalidArgumentException(sprintf('Redis option "%s" must be a string', $key));
        }

        return $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intValue(array $config, string $key, int $default): int
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        if (!is_int($config[$key]) && !(is_string($config[$key]) && preg_match('/^-?\d+$/', $config[$key]) === 1)) {
            throw new \InvalidArgumentException(sprintf('Redis option "%s" must be an integer', $key));
        }

        return (int) $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatValue(array $config, string $key, float $default): float
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        if (!is_int($config[$key]) && !is_float($config[$key]) && !is_string($config[$key])) {
            throw new \InvalidArgumentException(sprintf('Redis option "%s" must be numeric', $key));
        }

        $value = (float) $config[$key];

        if (!is_finite($value)) {
            throw new \InvalidArgumentException(sprintf('Redis option "%s" must be finite', $key));
        }

        return $value;
    }

    private static function validateTimeout(float $value, string $name): void
    {
        if (!is_finite($value) || $value <= 0.0) {
            throw new \InvalidArgumentException($name . ' must be a finite positive number');
        }
    }
}
