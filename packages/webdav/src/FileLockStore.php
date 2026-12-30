<?php

declare(strict_types=1);

namespace Renesans\WebDav;

use InvalidArgumentException;
use Renesans\WebDav\Internal\FileMutex;
use Renesans\WebDav\Internal\LockCodec;
use RuntimeException;

final class FileLockStore implements AtomicLockStoreInterface
{
    private readonly string $directory;

    private readonly FileMutex $mutex;

    public function __construct(string $directory)
    {
        if (\trim($directory) === '' || \str_contains($directory, "\0")) {
            throw new InvalidArgumentException('Lock store directory must be a valid path');
        }

        if (!\is_dir($directory) && !self::quietBool(static fn (): bool => \mkdir($directory, 0700, true)) && !\is_dir($directory)) {
            throw new RuntimeException('Unable to create lock store directory: ' . $directory);
        }

        $real = \realpath($directory);

        if ($real === false) {
            throw new RuntimeException('Unable to resolve lock store directory: ' . $directory);
        }

        $this->directory = $real;
        $this->mutex = new FileMutex($this->directory . '/.transaction.lock');
    }

    public function get(string $token): ?Lock
    {
        $path = $this->lockPath($token);

        if (!\is_file($path)) {
            return null;
        }

        $contents = self::quietMixed(static fn (): mixed => \file_get_contents($path));

        if (!\is_string($contents)) {
            throw new RuntimeException('Unable to read lock entry');
        }

        return LockCodec::decode($contents);
    }

    public function save(Lock $lock): void
    {
        $target = $this->lockPath($lock->token);
        $temporary = $this->directory . '/.entry-' . \bin2hex(\random_bytes(16)) . '.tmp';
        $payload = LockCodec::encode($lock);

        try {
            if (self::quietIntOrFalse(static fn (): int|false => \file_put_contents($temporary, $payload, \LOCK_EX)) === false) {
                throw new RuntimeException('Unable to write lock entry');
            }

            self::quietBool(static fn (): bool => \chmod($temporary, 0600));

            if (!self::quietBool(static fn (): bool => \rename($temporary, $target))) {
                throw new RuntimeException('Unable to replace lock entry');
            }

            $temporary = '';
        } finally {
            if ($temporary !== '' && \is_file($temporary)) {
                self::quietBool(static fn (): bool => \unlink($temporary));
            }
        }
    }

    public function delete(string $token): void
    {
        $path = $this->lockPath($token);

        if (\is_file($path) && !self::quietBool(static fn (): bool => \unlink($path)) && self::fileExists($path)) {
            throw new RuntimeException('Unable to delete lock entry');
        }
    }

    /**
     * @return list<Lock>
     */
    public function all(): array
    {
        $files = \glob($this->directory . '/*.lock');
        $paths = $files === false ? [] : $files;
        $locks = [];

        foreach ($paths as $path) {
            if (\basename($path) === '.transaction.lock' || !\is_file($path)) {
                continue;
            }

            $contents = self::quietMixed(static fn (): mixed => \file_get_contents($path));

            if (!\is_string($contents)) {
                continue;
            }

            $locks[] = LockCodec::decode($contents);
        }

        return $locks;
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function transaction(callable $operation): mixed
    {
        return $this->mutex->run($operation);
    }

    private function lockPath(string $token): string
    {
        return $this->directory . '/' . \sha1($token) . '.lock';
    }

    private static function fileExists(string $path): bool
    {
        return \is_file($path);
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        $result = self::quietMixed($operation);

        return \is_int($result) ? $result : false;
    }

    private static function quietBool(callable $operation): bool
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            return (bool) $operation();
        } finally {
            \restore_error_handler();
        }
    }

    private static function quietMixed(callable $operation): mixed
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            \restore_error_handler();
        }
    }
}
