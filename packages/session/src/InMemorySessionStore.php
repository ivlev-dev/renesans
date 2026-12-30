<?php

declare(strict_types=1);

namespace Renesans\Session;

use InvalidArgumentException;

final class InMemorySessionStore implements SessionStoreInterface, SessionStoreTouchInterface, SessionStoreClockInterface, SessionStoreLockInterface, SessionStoreUserInterface
{
    /**
     * @var array<string, array{data: array<string, mixed>, expiresAt: int, updatedAt: int}>
     */
    private array $sessions = [];

    /**
     * @var array<string, array{token: string, expiresAt: int}>
     */
    private array $locks = [];

    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function acquireLock(string $id, string $token, int $ttlSeconds): bool
    {
        if ($id === '' || $token === '') {
            throw new InvalidArgumentException('Session lock id and token must not be empty');
        }

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Session lock TTL must be positive');
        }

        $now = $this->now();
        $existing = $this->locks[$id] ?? null;

        if ($existing !== null && $existing['expiresAt'] > $now) {
            return false;
        }

        $this->locks[$id] = ['token' => $token, 'expiresAt' => $now + $ttlSeconds];

        return true;
    }

    public function releaseLock(string $id, string $token): void
    {
        $existing = $this->locks[$id] ?? null;

        if ($existing === null || !hash_equals($existing['token'], $token)) {
            return;
        }

        unset($this->locks[$id]);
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

    public function destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int
    {
        if ($userId === '' || $sessionKey === '') {
            return 0;
        }

        $removed = 0;
        $now = $this->now();

        foreach ($this->sessions as $id => $entry) {
            if ($entry['expiresAt'] <= $now) {
                unset($this->sessions[$id]);

                continue;
            }

            if (self::matchesUser($entry['data'], $sessionKey, $userId)) {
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

    /**
     * @param array<string, mixed> $payload
     */
    private static function matchesUser(array $payload, string $sessionKey, string $userId): bool
    {
        $value = $payload[$sessionKey] ?? null;

        if (is_array($payload['data'] ?? null)) {
            $value = $payload['data'][$sessionKey] ?? $value;
        }

        return (is_string($value) || is_int($value)) && (string) $value === $userId;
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
