<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use InvalidArgumentException;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockManager;
use Renesans\WebDav\LockScope;
use Renesans\WebDav\PathNormalizer;

final class LockIndex
{
    /**
     * @var list<Lock>|null
     */
    private ?array $locks = null;

    /**
     * @var array<string, Lock>|null
     */
    private ?array $byToken = null;

    /**
     * @var array<string, list<int>>|null
     */
    private ?array $byPath = null;

    public function __construct(
        private readonly LockManager $manager,
    ) {
    }

    public function invalidate(): void
    {
        $this->locks = null;
        $this->byToken = null;
        $this->byPath = null;
    }

    public function get(string $token): ?Lock
    {
        $this->snapshot();
        $lock = $this->byToken[$token] ?? null;

        if ($lock === null || $lock->isExpired()) {
            return null;
        }

        return $lock;
    }

    public function hasAnyLocks(): bool
    {
        return $this->snapshot() !== [];
    }

    /**
     * @return list<Lock>
     */
    public function getApplicableLocks(string $path): array
    {
        $locks = $this->snapshot();

        if ($locks === []) {
            return [];
        }

        $path = PathNormalizer::normalize($path);
        $byPath = $this->byPath ?? [];
        $indices = [];

        foreach ($byPath[$path] ?? [] as $index) {
            $indices[$index] = true;
        }

        if ($path !== '/') {
            $ancestor = $path;

            while (true) {
                $slash = \strrpos($ancestor, '/');

                if ($slash === false) {
                    break;
                }

                $ancestor = $slash === 0 ? '/' : \substr($ancestor, 0, $slash);

                if ($ancestor === $path) {
                    break;
                }

                foreach ($byPath[$ancestor] ?? [] as $index) {
                    if ($locks[$index]->isDeep()) {
                        $indices[$index] = true;
                    }
                }

                if ($ancestor === '/') {
                    break;
                }
            }
        }

        if ($indices === []) {
            return [];
        }

        if (\count($indices) > 1) {
            \ksort($indices);
        }

        $result = [];

        foreach ($indices as $index => $unused) {
            $result[] = $locks[$index];
        }

        return $result;
    }

    /**
     * @return list<Lock>
     */
    public function getDescendantLocks(string $path): array
    {
        $locks = $this->snapshot();

        if ($locks === []) {
            return [];
        }

        $path = PathNormalizer::normalize($path);
        $prefix = $path === '/' ? '/' : $path . '/';
        $result = [];

        foreach ($locks as $lock) {
            $lockPath = $lock->path;

            if ($lockPath === $path) {
                continue;
            }

            if ($path === '/' || \str_starts_with($lockPath, $prefix)) {
                $result[] = $lock;
            }
        }

        return $result;
    }

    /**
     * @return list<Lock>
     */
    public function findConflicts(string $path, LockScope $scope, int $depth): array
    {
        if ($depth !== Lock::DEPTH_ZERO && $depth !== Lock::DEPTH_INFINITY) {
            throw new InvalidArgumentException('Lock depth must be 0 or infinity');
        }

        $path = PathNormalizer::normalize($path);
        $locks = $this->snapshot();

        if ($locks === []) {
            return [];
        }

        $conflicts = [];

        foreach ($locks as $lock) {
            if (!$lock->overlaps($path, $depth)) {
                continue;
            }

            if ($scope === LockScope::Exclusive || $lock->scope === LockScope::Exclusive) {
                $conflicts[] = $lock;
            }
        }

        return $conflicts;
    }

    public function tokenValidForPath(string $token, string $path): bool
    {
        $path = PathNormalizer::normalize($path);
        $this->snapshot();
        $lock = $this->byToken[$token] ?? null;

        return $lock !== null && !$lock->isExpired() && $lock->covers($path);
    }

    public function addLock(Lock $lock): void
    {
        if ($this->locks === null) {
            return;
        }

        foreach ($this->locks as $index => $existing) {
            if ($existing->token === $lock->token) {
                $this->locks[$index] = $lock;
                $this->rebuildMaps();

                return;
            }
        }

        $this->locks[] = $lock;
        $this->rebuildMaps();
    }

    public function remove(string $token): void
    {
        if ($this->locks === null) {
            return;
        }

        $remaining = [];
        $changed = false;

        foreach ($this->locks as $lock) {
            if ($lock->token === $token) {
                $changed = true;

                continue;
            }

            $remaining[] = $lock;
        }

        if (!$changed) {
            return;
        }

        $this->locks = $remaining;
        $this->rebuildMaps();
    }

    public function removeUnderPath(string $path): void
    {
        if ($this->locks === null) {
            return;
        }

        $path = PathNormalizer::normalize($path);
        $remaining = [];
        $changed = false;

        foreach ($this->locks as $lock) {
            if (self::isAtOrUnder($lock->path, $path)) {
                $changed = true;

                continue;
            }

            $remaining[] = $lock;
        }

        if (!$changed) {
            return;
        }

        $this->locks = $remaining;
        $this->rebuildMaps();
    }

    /**
     * @return list<Lock>
     */
    private function snapshot(): array
    {
        if ($this->locks === null) {
            $locks = $this->manager->activeLocks();

            if ($locks === []) {
                $this->locks = [];
                $this->byToken = [];
                $this->byPath = [];

                return $this->locks;
            }

            $this->locks = $locks;
            $this->rebuildMaps();
        }

        return $this->locks;
    }

    private function rebuildMaps(): void
    {
        $byToken = [];
        $byPath = [];

        foreach ($this->locks ?? [] as $index => $lock) {
            $byToken[$lock->token] = $lock;
            $byPath[$lock->path][] = $index;
        }

        $this->byToken = $byToken;
        $this->byPath = $byPath;
    }

    private static function isAtOrUnder(string $path, string $root): bool
    {
        if ($path === $root) {
            return true;
        }

        if ($root === '/') {
            return true;
        }

        return \str_starts_with($path, $root . '/');
    }
}
