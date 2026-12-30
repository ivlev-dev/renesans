<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\DriverInterface;
use Renesans\EventLoop\EventLoop;

final class SqliteDriver implements DriverInterface
{
    public function connect(ConnectionOptions $options, ?EventLoop $loop = null): ConnectionInterface
    {
        $path = $options->database;

        if ($path === '') {
            $configuredPath = $options->getOption('path', ':memory:');
            $path = \is_string($configuredPath) ? $configuredPath : ':memory:';
        }

        if ($path === '') {
            $path = ':memory:';
        }

        $busyTimeout = $options->getOption('busy_timeout', 5000);

        if (!\is_int($busyTimeout) && !\is_numeric($busyTimeout)) {
            throw new \InvalidArgumentException('SQLite busy_timeout option must be an integer');
        }

        $busyTimeout = (int) $busyTimeout;

        if ($busyTimeout < 0) {
            throw new \InvalidArgumentException('SQLite busy_timeout option must not be negative');
        }

        $requestTimeout = $options->getOption('request_timeout', 30.0);

        if (!\is_int($requestTimeout) && !\is_float($requestTimeout) && !\is_numeric($requestTimeout)) {
            throw new \InvalidArgumentException('SQLite request_timeout option must be numeric');
        }

        $requestTimeout = (float) $requestTimeout;

        if ($requestTimeout <= 0.0) {
            throw new \InvalidArgumentException('SQLite request_timeout option must be positive');
        }

        if ($path !== ':memory:') {
            if (\str_contains($path, "\0")) {
                throw new \InvalidArgumentException('SQLite database path must not contain a null byte');
            }

            if (\is_link($path)) {
                throw new \InvalidArgumentException('SQLite database path must not be a symbolic link');
            }
        }

        $isMemory = $path === ':memory:';
        $journalMode = $options->getOption('journal_mode', $isMemory ? null : 'WAL');

        if ($journalMode !== null) {
            if (!\is_string($journalMode)) {
                throw new \InvalidArgumentException('SQLite journal_mode option must be a string');
            }

            $normalizedJournal = \strtoupper(\trim($journalMode));

            if ($normalizedJournal !== '' && !\in_array($normalizedJournal, ['DELETE', 'TRUNCATE', 'PERSIST', 'MEMORY', 'WAL', 'OFF'], true)) {
                throw new \InvalidArgumentException('Unsupported SQLite journal_mode: ' . $journalMode);
            }
        }

        $foreignKeys = self::parseBoolOption($options->getOption('foreign_keys', true), 'foreign_keys');

        $defaultSynchronous = $journalMode !== null && \strtoupper(\trim((string) $journalMode)) === 'WAL' ? 'NORMAL' : null;
        $synchronous = $options->getOption('synchronous', $defaultSynchronous);

        if ($synchronous !== null) {
            if (!\is_string($synchronous)) {
                throw new \InvalidArgumentException('SQLite synchronous option must be a string');
            }

            $normalizedSynchronous = \strtoupper(\trim($synchronous));

            if ($normalizedSynchronous !== '' && !\in_array($normalizedSynchronous, ['OFF', 'NORMAL', 'FULL', 'EXTRA', '0', '1', '2', '3'], true)) {
                throw new \InvalidArgumentException('Unsupported SQLite synchronous mode: ' . $synchronous);
            }
        }

        $config = [
            'path' => $path,
            'busy_timeout' => $busyTimeout,
            'journal_mode' => $journalMode,
            'foreign_keys' => $foreignKeys,
            'synchronous' => $synchronous,
        ];

        return new SqliteConnection($config, $loop, $requestTimeout);
    }

    public function getName(): string
    {
        return 'sqlite';
    }

    private static function parseBoolOption(mixed $value, string $name): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        if ($value === 0 || $value === 1) {
            return $value === 1;
        }

        if (\is_string($value)) {
            $normalized = \strtolower(\trim($value));

            if (\in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }

            if (\in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        throw new \InvalidArgumentException('SQLite ' . $name . ' option must be a boolean');
    }
}
