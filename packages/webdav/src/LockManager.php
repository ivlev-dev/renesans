<?php

declare(strict_types=1);

namespace Renesans\WebDav;

use InvalidArgumentException;
use Renesans\WebDav\Exceptions\LockedException;

final class LockManager
{
    public function __construct(
        private readonly LockStoreInterface $store,
        private readonly int $defaultTimeout = 3600,
        private readonly int $maxTimeout = 86400,
    ) {
    }

    /**
     * @return list<Lock>
     */
    public function activeLocks(): array
    {
        if ($this->store instanceof InMemoryLockStore && $this->store->isEmpty()) {
            return [];
        }

        $now = \time();
        $active = [];

        foreach ($this->store->all() as $lock) {
            if ($lock->isExpired($now)) {
                $this->store->delete($lock->token);

                continue;
            }

            $active[] = $lock;
        }

        return $active;
    }

    public function get(string $token): ?Lock
    {
        $lock = $this->store->get($token);

        if ($lock === null) {
            return null;
        }

        if ($lock->isExpired()) {
            $this->store->delete($token);

            return null;
        }

        return $lock;
    }

    /**
     * @return list<Lock>
     */
    public function getApplicableLocks(string $path): array
    {
        $path = PathNormalizer::normalize($path);
        $applicable = [];

        foreach ($this->activeLocks() as $lock) {
            if ($lock->covers($path)) {
                $applicable[] = $lock;
            }
        }

        return $applicable;
    }

    /**
     * @return list<Lock>
     */
    public function getDescendantLocks(string $path): array
    {
        $path = PathNormalizer::normalize($path);
        $descendants = [];

        foreach ($this->activeLocks() as $lock) {
            if (PathNormalizer::isDescendant($lock->path, $path)) {
                $descendants[] = $lock;
            }
        }

        return $descendants;
    }

    /**
     * @return list<Lock>
     */
    public function findConflicts(string $path, LockScope $scope, int $depth): array
    {
        self::assertDepth($depth);
        $path = PathNormalizer::normalize($path);
        $conflicts = [];

        foreach ($this->activeLocks() as $lock) {
            if (!$lock->overlaps($path, $depth)) {
                continue;
            }

            if ($scope === LockScope::Exclusive || $lock->scope === LockScope::Exclusive) {
                $conflicts[] = $lock;
            }
        }

        return $conflicts;
    }

    public function create(
        string $path,
        LockScope $scope,
        int $depth,
        string $ownerXml,
        ?int $timeout = null,
        ?int $now = null,
    ): Lock {
        self::assertDepth($depth);
        $path = PathNormalizer::normalize($path);

        if ($this->findConflicts($path, $scope, $depth) !== []) {
            throw new LockedException('Resource is locked');
        }

        return $this->createUnchecked($path, $scope, $depth, $ownerXml, $timeout, $now);
    }

    public function createUnchecked(
        string $path,
        LockScope $scope,
        int $depth,
        string $ownerXml,
        ?int $timeout = null,
        ?int $now = null,
    ): Lock {
        self::assertDepth($depth);
        $path = PathNormalizer::normalize($path);
        $timeout = $this->clampTimeout($timeout ?? $this->defaultTimeout);
        $now ??= \time();
        $token = 'opaquelocktoken:' . self::uuidV4();

        $lock = new Lock(
            $token,
            $path,
            $scope,
            $depth,
            $ownerXml,
            $timeout,
            $now + $timeout,
            $now,
        );

        $this->store->save($lock);

        return $lock;
    }

    public function refresh(string $token, ?int $timeout = null, ?int $now = null): ?Lock
    {
        $lock = $this->store->get($token);

        if ($lock === null) {
            return null;
        }

        $now ??= \time();

        if ($lock->isExpired($now)) {
            $this->store->delete($token);

            return null;
        }

        $timeout = $this->clampTimeout($timeout ?? $this->defaultTimeout);
        $updated = $lock->withTimeout($timeout, $now);
        $this->store->save($updated);

        return $updated;
    }

    public function release(string $token): bool
    {
        if ($this->store->get($token) === null) {
            return false;
        }

        $this->store->delete($token);

        return true;
    }

    public function deleteUnderPath(string $path): void
    {
        if ($this->store instanceof InMemoryLockStore && $this->store->isEmpty()) {
            return;
        }

        $path = PathNormalizer::normalize($path);

        foreach ($this->store->all() as $lock) {
            if ($lock->path === $path || PathNormalizer::isDescendant($lock->path, $path)) {
                $this->store->delete($lock->token);
            }
        }
    }

    public function tokenValidForPath(string $token, string $path): bool
    {
        $path = PathNormalizer::normalize($path);
        $lock = $this->get($token);

        return $lock !== null && $lock->covers($path);
    }

    private static function assertDepth(int $depth): void
    {
        if ($depth !== Lock::DEPTH_ZERO && $depth !== Lock::DEPTH_INFINITY) {
            throw new InvalidArgumentException('Lock depth must be 0 or infinity');
        }
    }

    private function clampTimeout(int $timeout): int
    {
        return \max(1, \min($timeout, $this->maxTimeout));
    }

    private static function uuidV4(): string
    {
        $bytes = \random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3f) | 0x80);
        $hex = \bin2hex($bytes);

        return \sprintf(
            '%s-%s-%s-%s-%s',
            \substr($hex, 0, 8),
            \substr($hex, 8, 4),
            \substr($hex, 12, 4),
            \substr($hex, 16, 4),
            \substr($hex, 20, 12),
        );
    }
}
