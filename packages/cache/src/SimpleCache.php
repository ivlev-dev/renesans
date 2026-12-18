<?php

declare(strict_types=1);

namespace Renesans\Cache;

use DateInterval;
use DateTimeImmutable;
use Psr\SimpleCache\CacheInterface;
use Renesans\Cache\Exception\InvalidArgumentException;
use Renesans\Cache\Store\StoreInterface;

final class SimpleCache implements CacheInterface
{
    private const RESERVED_CHARACTERS = '{}()/\\@:';

    public function __construct(
        private readonly StoreInterface $store,
        private readonly string $namespace = '',
    ) {
    }

    public function get(mixed $key, mixed $default = null): mixed
    {
        $validated = $this->validateKey($key);
        $storeKey = $this->storeKey($validated);
        $entry = $this->store->get($storeKey);

        if ($entry === null) {
            return $default;
        }

        if ($entry->expiresAt !== null && $entry->expiresAt <= microtime(true)) {
            $this->store->delete($storeKey);

            return $default;
        }

        return $entry->value;
    }

    public function set(mixed $key, mixed $value, mixed $ttl = null): bool
    {
        $validated = $this->validateKey($key);
        $expiresAt = $this->resolveExpiration($ttl);
        $this->write($this->storeKey($validated), $value, $expiresAt);

        return true;
    }

    public function delete(mixed $key): bool
    {
        $validated = $this->validateKey($key);

        return $this->store->delete($this->storeKey($validated));
    }

    public function clear(): bool
    {
        return $this->store->clear();
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $validated = [];

        foreach ($keys as $key) {
            $validated[] = $this->validateKey($key);
        }

        $values = [];

        foreach ($validated as $key) {
            $storeKey = $this->storeKey($key);
            $entry = $this->store->get($storeKey);

            if ($entry === null) {
                $values[$key] = $default;
                continue;
            }

            if ($entry->expiresAt !== null && $entry->expiresAt <= microtime(true)) {
                $this->store->delete($storeKey);
                $values[$key] = $default;
                continue;
            }

            $values[$key] = $entry->value;
        }

        return $values;
    }

    /**
     * @param iterable<string, mixed> $values
     */
    public function setMultiple(iterable $values, mixed $ttl = null): bool
    {
        $entries = [];

        foreach ($values as $key => $value) {
            $validated = $this->validateKey($key);
            $entries[] = [$validated, $value];
        }

        $expiresAt = $this->resolveExpiration($ttl);

        foreach ($entries as [$key, $value]) {
            $this->write($this->storeKey($key), $value, $expiresAt);
        }

        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        $validated = [];

        foreach ($keys as $key) {
            $validated[] = $this->validateKey($key);
        }

        $success = true;

        foreach ($validated as $key) {
            if (!$this->store->delete($this->storeKey($key))) {
                $success = false;
            }
        }

        return $success;
    }

    public function has(mixed $key): bool
    {
        $validated = $this->validateKey($key);
        $storeKey = $this->storeKey($validated);
        $entry = $this->store->get($storeKey);

        if ($entry === null) {
            return false;
        }

        if ($entry->expiresAt !== null && $entry->expiresAt <= microtime(true)) {
            $this->store->delete($storeKey);

            return false;
        }

        return true;
    }

    private function write(string $storeKey, mixed $value, ?float $expiresAt): void
    {
        if ($expiresAt !== null && $expiresAt <= microtime(true)) {
            $this->store->delete($storeKey);

            return;
        }

        $this->store->set($storeKey, $value, $expiresAt);
    }

    private function resolveExpiration(mixed $ttl): ?float
    {
        if ($ttl === null) {
            return null;
        }

        if (is_int($ttl)) {
            return microtime(true) + $ttl;
        }

        if ($ttl instanceof DateInterval) {
            $target = (new DateTimeImmutable())->add($ttl);

            return (float) $target->format('U.u');
        }

        throw new InvalidArgumentException('TTL must be an integer, DateInterval or null');
    }

    private function validateKey(mixed $key): string
    {
        if (!is_string($key) || $key === '') {
            throw new InvalidArgumentException('Cache key must be a non-empty string');
        }

        if (strpbrk($key, self::RESERVED_CHARACTERS) !== false) {
            throw new InvalidArgumentException(sprintf('Cache key "%s" contains reserved characters', $key));
        }

        return $key;
    }

    private function storeKey(string $key): string
    {
        return $this->namespace === '' ? $key : $this->namespace . ':' . $key;
    }
}
