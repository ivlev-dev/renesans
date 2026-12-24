<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Support;

use Renesans\WebDav\Lock;
use Renesans\WebDav\LockScope;
use Renesans\WebDav\LockStoreInterface;

final class FileBackedLockStore implements LockStoreInterface
{
    public function __construct(
        private readonly string $directory,
        private readonly int $readDelayMicroseconds = 0,
    ) {
    }

    public function get(string $token): ?Lock
    {
        return $this->readLock($this->lockPath($token));
    }

    public function save(Lock $lock): void
    {
        \file_put_contents($this->lockPath($lock->token), \serialize($lock), \LOCK_EX);
    }

    public function delete(string $token): void
    {
        $path = $this->lockPath($token);

        if (\is_file($path)) {
            \unlink($path);
        }
    }

    /**
     * @return list<Lock>
     */
    public function all(): array
    {
        $locks = [];
        $files = \glob($this->directory . '/*.lock');
        $paths = $files === false ? [] : $files;

        foreach ($paths as $path) {
            $lock = $this->readLock($path);

            if ($lock !== null) {
                $locks[] = $lock;
            }
        }

        if ($this->readDelayMicroseconds > 0) {
            \usleep($this->readDelayMicroseconds);
        }

        return $locks;
    }

    private function lockPath(string $token): string
    {
        return $this->directory . '/' . \sha1($token) . '.lock';
    }

    private function readLock(string $path): ?Lock
    {
        if (!\is_file($path)) {
            return null;
        }

        $contents = @\file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        $lock = @\unserialize($contents, ['allowed_classes' => [Lock::class, LockScope::class]]);

        return $lock instanceof Lock ? $lock : null;
    }
}
