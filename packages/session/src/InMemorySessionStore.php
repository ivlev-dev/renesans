<?php

declare(strict_types=1);

namespace Renesans\Session;

use InvalidArgumentException;

final class InMemorySessionStore implements SessionStoreInterface, SessionStoreTouchInterface, SessionStoreClockInterface
{
    /**
     * @var array<string, array{data: array<string, mixed>, expiresAt: int, updatedAt: int}>
     */
    private array $sessions = [];

    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function read(string $id): ?array
    {
        $entry = $this->sessions[$id] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expiresAt'] <= $this->now()) {
            unset($this->sessions[$id]);

            return null;
        }

        return $entry['data'];
    }

    public function write(string $id, array $data, int $ttlSeconds): void
    {
        if ($id === '') {
            throw new InvalidArgumentException('Session ID must not be empty');
        }

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Session TTL must be positive');
        }

        $this->persist($id, $data, $ttlSeconds, $this->now());
    }

    public function writeAt(string $id, array $data, int $ttlSeconds, int $now): void
    {
        if ($id === '') {
            throw new InvalidArgumentException('Session ID must not be empty');
        }

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Session TTL must be positive');
        }

        $this->persist($id, $data, $ttlSeconds, $now);
    }

    public function touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool
    {
        if ($id === '') {
            throw new InvalidArgumentException('Session ID must not be empty');
        }

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Session TTL must be positive');
        }

        if (!isset($this->sessions[$id])) {
            return false;
        }

        return $this->touchAt($id, $ttlSeconds, $lastActivityAt, $this->now());
    }

    public function touchAt(string $id, int $ttlSeconds, ?int $lastActivityAt, int $now): bool
    {
        if ($id === '') {
            throw new InvalidArgumentException('Session ID must not be empty');
        }

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Session TTL must be positive');
        }

        $entry = $this->sessions[$id] ?? null;

        if ($entry === null) {
            return false;
        }

        if ($entry['expiresAt'] <= $now) {
            unset($this->sessions[$id]);

            return false;
        }

        $entry['expiresAt'] = $now + $ttlSeconds;
        $entry['updatedAt'] = $now;

        if (array_key_exists('lastActivityAt', $entry['data'])) {
            $entry['data']['lastActivityAt'] = $lastActivityAt ?? $now;
        }

        $this->sessions[$id] = $entry;

        return true;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function persist(string $id, array $data, int $ttlSeconds, int $now): void
    {
        $this->sessions[$id] = [
            'data' => $data,
            'expiresAt' => $now + $ttlSeconds,
            'updatedAt' => $now,
        ];
    }

    public function destroy(string $id): void
    {
        unset($this->sessions[$id]);
    }

    public function gc(int $maxLifetimeSeconds): int
    {
        if ($maxLifetimeSeconds < 0) {
            throw new InvalidArgumentException('Session GC max lifetime must not be negative');
        }

        $now = $this->now();
        $cutoff = $now - $maxLifetimeSeconds;
        $removed = 0;

        foreach ($this->sessions as $id => $entry) {
            if ($entry['expiresAt'] <= $now || $entry['updatedAt'] <= $cutoff) {
                unset($this->sessions[$id]);
                $removed++;
            }
        }

        return $removed;
    }

    public function clear(): void
    {
        $this->sessions = [];
    }

    public function count(): int
    {
        return count($this->sessions);
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
