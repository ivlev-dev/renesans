<?php

declare(strict_types=1);

namespace Renesans\Session;

use InvalidArgumentException;

final class Session
{
    private string $id;

    /**
     * @var array<string, mixed>
     */
    private array $data = [];

    /**
     * @var array<string, mixed>
     */
    private array $flashCurrent = [];

    /**
     * @var array<string, mixed>
     */
    private array $flashNext = [];

    private bool $flashAged = false;

    private ?string $csrfToken = null;

    private int $createdAt;

    private int $lastActivityAt;

    private bool $isNew;

    private bool $dirty = false;

    private bool $destroyed = false;

    private bool $persistedDestroyed = false;

    private bool $cookieRequired;

    private bool $regenerated = false;

    /**
     * @var list<string>
     */
    private array $oldIds = [];

    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    private readonly int $idBytes;

    /**
     * @var (\Closure(): void)|null
     */
    private ?\Closure $lockReleaser = null;

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $flash
     */
    public function __construct(
        string $id,
        array $data = [],
        ?int $createdAt = null,
        ?int $lastActivityAt = null,
        array $flash = [],
        ?string $csrfToken = null,
        bool $isNew = true,
        ?\Closure $clock = null,
        int $idBytes = 32,
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('Session ID must not be empty');
        }

        if ($idBytes < 1 || $idBytes > 128) {
            throw new InvalidArgumentException('Session ID size must be positive');
        }

        $this->clock = $clock ?? static fn (): int => time();
        $this->id = $id;
        $this->idBytes = $idBytes;
        $this->data = $data === [] ? [] : self::validateData($data);
        $this->flashCurrent = $flash === [] ? [] : self::validateData($flash);
        $this->csrfToken = $csrfToken === '' ? null : $csrfToken;

        if ($createdAt === null || $lastActivityAt === null) {
            $now = ($this->clock)();
            $createdAt ??= $now;
            $lastActivityAt ??= $createdAt;
        }

        $this->createdAt = $createdAt;
        $this->lastActivityAt = $lastActivityAt;
        $this->isNew = $isNew;
        $this->cookieRequired = $isNew;
    }

    public function __destruct()
    {
        $this->releaseAttachedLock();
    }

    /**
     * @internal
     */
    public function attachLockReleaser(\Closure $releaser): void
    {
        $this->releaseAttachedLock();
        $this->lockReleaser = $releaser;
    }

    /**
     * @internal
     */
    public function releaseAttachedLock(): void
    {
        $releaser = $this->lockReleaser;
        $this->lockReleaser = null;

        if ($releaser === null) {
            return;
        }

        try {
            $releaser();
        } catch (\Throwable $error) {
            \error_log(sprintf(
                'Session lock release failed: %s: %s',
                $error::class,
                $error->getMessage(),
            ));
        }
    }

    public function isPersistedDestroyed(): bool
    {
        return $this->persistedDestroyed;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromStorage(string $id, array $payload, \Closure $clock, int $idBytes = 32): self
    {
        $createdAt = $payload['createdAt'] ?? null;
        $lastActivityAt = $payload['lastActivityAt'] ?? null;
        $rawData = $payload['data'] ?? null;
        $rawFlash = $payload['flash'] ?? null;
        $csrfToken = $payload['csrfToken'] ?? null;

        if (
            !is_int($createdAt)
            || $createdAt < 0
            || !is_int($lastActivityAt)
            || $lastActivityAt < 0
            || !is_array($rawData)
            || !is_array($rawFlash)
            || ($csrfToken !== null && (!is_string($csrfToken) || $csrfToken === ''))
        ) {
            throw new InvalidSessionException('Corrupted session data');
        }

        try {
            return new self(
                $id,
                $rawData,
                $createdAt,
                $lastActivityAt,
                $rawFlash,
                $csrfToken,
                false,
                $clock,
                $idBytes,
            );
        } catch (InvalidArgumentException $error) {
            throw new InvalidSessionException('Corrupted session data', 0, $error);
        }
    }

    public function id(): string
    {
        return $this->id;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        self::assertKey($key);

        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        self::assertKey($key);
        self::assertSerializableValue($value);
        $this->data[$key] = $value;
        $this->dirty = true;
    }

    public function has(string $key): bool
    {
        self::assertKey($key);

        return array_key_exists($key, $this->data);
    }

    public function remove(string $key): void
    {
        self::assertKey($key);

        if (array_key_exists($key, $this->data)) {
            unset($this->data[$key]);
            $this->dirty = true;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->data;
    }

    public function clear(): void
    {
        if ($this->data !== []) {
            $this->data = [];
            $this->dirty = true;
        }
    }

    public function push(string $key, mixed $value): void
    {
        self::assertKey($key);
        self::assertSerializableValue($value);

        if (!array_key_exists($key, $this->data)) {
            $this->data[$key] = [$value];
            $this->dirty = true;

            return;
        }

        if (!is_array($this->data[$key])) {
            throw new InvalidArgumentException(sprintf('Session value for key "%s" is not an array', $key));
        }

        /** @var array<array-key, mixed> $items */
        $items = $this->data[$key];
        $items[] = $value;
        $this->data[$key] = $items;
        $this->dirty = true;

    }

    public function pull(string $key, mixed $default = null): mixed
    {
        self::assertKey($key);

        if (!array_key_exists($key, $this->data)) {
            return $default;
        }

        $value = $this->data[$key];
        unset($this->data[$key]);
        $this->dirty = true;

        return $value;
    }

    public function flash(string $key, mixed $value): void
    {
        self::assertKey($key);
        self::assertSerializableValue($value);
        $this->flashNext[$key] = $value;
        $this->flashAged = false;
        $this->dirty = true;
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        self::assertKey($key);

        if (array_key_exists($key, $this->flashNext)) {
            return $this->flashNext[$key];
        }

        return array_key_exists($key, $this->flashCurrent) ? $this->flashCurrent[$key] : $default;
    }

    public function hasFlash(string $key): bool
    {
        self::assertKey($key);

        return array_key_exists($key, $this->flashNext) || array_key_exists($key, $this->flashCurrent);
    }

    /**
     * @return array<string, mixed>
     */
    public function allFlash(): array
    {
        return array_replace($this->flashCurrent, $this->flashNext);
    }

    public function reflash(?string $key = null): void
    {
        if ($key !== null) {
            self::assertKey($key);

            if (!array_key_exists($key, $this->flashCurrent)) {
                return;
            }

            if (!array_key_exists($key, $this->flashNext)) {
                $this->flashNext[$key] = $this->flashCurrent[$key];
                $this->flashAged = false;
                $this->dirty = true;
            }

            return;
        }

        if ($this->flashCurrent === []) {
            return;
        }

        $changed = false;

        foreach ($this->flashCurrent as $flashKey => $value) {
            if (!array_key_exists($flashKey, $this->flashNext)) {
                $this->flashNext[$flashKey] = $value;
                $changed = true;
            }
        }

        if ($changed) {
            $this->flashAged = false;
            $this->dirty = true;
        }
    }

    public function keep(?string $key = null): void
    {
        $this->reflash($key);
    }

    public function ageFlash(): void
    {
        if ($this->flashAged && $this->flashNext === []) {
            return;
        }

        if ($this->flashCurrent === [] && $this->flashNext === []) {
            $this->flashAged = true;

            return;
        }

        $changed = $this->flashCurrent !== $this->flashNext;
        $this->flashCurrent = $this->flashNext;
        $this->flashNext = [];
        $this->flashAged = true;

        if ($changed) {
            $this->dirty = true;
        }
    }

    public function csrfToken(): string
    {
        if ($this->csrfToken === null || $this->csrfToken === '') {
            $this->csrfToken = bin2hex(random_bytes(32));
            $this->dirty = true;
        }

        return $this->csrfToken;
    }

    public function getCsrfToken(): string
    {
        return $this->csrfToken();
    }

    public function regenerateCsrfToken(): string
    {
        $this->csrfToken = bin2hex(random_bytes(32));
        $this->dirty = true;

        return $this->csrfToken;
    }

    public function validateCsrfToken(?string $token): bool
    {
        if ($token === null || $token === '' || $this->csrfToken === null || $this->csrfToken === '') {
            return false;
        }

        return hash_equals($this->csrfToken, $token);
    }

    public function regenerate(bool $destroyOld = true): void
    {
        $this->persistedDestroyed = false;
        $oldId = $this->id;
        $this->id = self::generateId($this->idBytes);

        if ($destroyOld) {
            $this->oldIds[] = $oldId;
        }

        $this->regenerated = true;
        $this->cookieRequired = true;
        $this->dirty = true;
    }

    public function invalidate(): void
    {
        $this->persistedDestroyed = false;
        $this->oldIds[] = $this->id;
        $this->id = self::generateId($this->idBytes);
        $this->data = [];
        $this->flashCurrent = [];
        $this->flashNext = [];
        $this->flashAged = false;
        $this->csrfToken = null;
        $this->isNew = true;
        $this->regenerated = true;
        $this->cookieRequired = true;
        $this->dirty = true;
    }

    public function destroy(): void
    {
        $this->destroyed = true;
        $this->persistedDestroyed = false;
        $this->data = [];
        $this->flashCurrent = [];
        $this->flashNext = [];
        $this->flashAged = false;
        $this->csrfToken = null;
        $this->cookieRequired = true;
        $this->dirty = true;
    }

    public function isNew(): bool
    {
        return $this->isNew;
    }

    public function isDirty(): bool
    {
        return $this->dirty;
    }

    public function isDestroyed(): bool
    {
        return $this->destroyed;
    }

    public function isRegenerated(): bool
    {
        return $this->regenerated;
    }

    public function requiresCookie(): bool
    {
        return $this->cookieRequired;
    }

    public function getCreatedAt(): int
    {
        return $this->createdAt;
    }

    public function getLastActivityAt(): int
    {
        return $this->lastActivityAt;
    }

    public function touch(?int $now = null): void
    {
        $this->lastActivityAt = $now ?? ($this->clock)();
        $this->dirty = true;
    }

    public function touchActivity(?int $now = null): void
    {
        $this->lastActivityAt = $now ?? ($this->clock)();
    }

    /**
     * @return list<string>
     */
    public function pendingDestroyIds(): array
    {
        if ($this->oldIds === []) {
            return [];
        }

        $ids = [];

        foreach ($this->oldIds as $oldId) {
            if ($oldId !== $this->id && !in_array($oldId, $ids, true)) {
                $ids[] = $oldId;
            }
        }

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    public function toStorage(): array
    {
        return [
            'createdAt' => $this->createdAt,
            'lastActivityAt' => $this->lastActivityAt,
            'data' => $this->data,
            'flash' => $this->flashCurrent,
            'csrfToken' => $this->csrfToken,
        ];
    }

    public function markPersisted(int $now): void
    {
        $wasDestroyed = $this->destroyed;
        $this->lastActivityAt = $now;
        $this->isNew = false;
        $this->dirty = false;
        $this->cookieRequired = false;
        $this->regenerated = false;
        $this->oldIds = [];
        $this->destroyed = false;
        $this->persistedDestroyed = $wasDestroyed;
        $this->lockReleaser = null;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>
     */
    private static function validateData(array $data): array
    {
        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Session data keys must be strings');
            }

            self::assertKey($key);
            self::assertSerializableValue($value);
        }

        return $data;
    }

    private static function assertSerializableValue(mixed $value): void
    {
        if ($value === null || is_string($value) || is_int($value) || is_bool($value)) {
            return;
        }

        if (is_float($value) && is_finite($value)) {
            return;
        }

        SessionCodec::assertSerializable($value);
    }

    private static function assertKey(string $key): void
    {
        if ($key === '' || str_contains($key, "\0")) {
            throw new InvalidArgumentException('Session key must be a non-empty string without null bytes');
        }
    }

    private static function generateId(int $bytes): string
    {
        return bin2hex(random_bytes($bytes > 0 ? $bytes : 1));
    }
}
