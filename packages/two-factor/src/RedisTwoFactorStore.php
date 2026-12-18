<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\Redis\RedisClient;
use Renesans\TwoFactor\Internal\VerificationStoreInterface;

final class RedisTwoFactorStore implements TwoFactorStoreInterface, VerificationStoreInterface
{
    private const string SAVE_FIELD_SCRIPT = <<<'LUA'
redis.call('HSET', KEYS[1], ARGV[1], ARGV[2], 'updated_at', ARGV[3])
redis.call('HSETNX', KEYS[1], 'created_at', ARGV[3])
return 1
LUA;

    private const string CLEAR_FIELD_SCRIPT = <<<'LUA'
redis.call('HDEL', KEYS[1], ARGV[1])
redis.call('HSET', KEYS[1], 'updated_at', ARGV[2])
return 1
LUA;

    private const string ENABLE_SCRIPT = <<<'LUA'
if redis.call('HEXISTS', KEYS[1], 'secret') == 0 then
    return 0
end
redis.call('HSET', KEYS[1], 'enabled', '1', 'enabled_at', ARGV[1], 'updated_at', ARGV[1])
return 1
LUA;

    private const string DISABLE_SCRIPT = <<<'LUA'
redis.call('HDEL', KEYS[1], 'enabled', 'enabled_at')
redis.call('HSET', KEYS[1], 'updated_at', ARGV[1])
return 1
LUA;

    private readonly Closure $clock;

    private readonly string $prefix;

    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:two_factor:',
        ?Closure $clock = null,
    ) {
        if ($prefix === '' || str_contains($prefix, "\0")) {
            throw new InvalidArgumentException('Redis two-factor prefix must be a non-empty string without null bytes.');
        }

        $this->prefix = $prefix;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function storeSecret(string $userId, string $secretBytes): void
    {
        self::assertUserId($userId);
        self::assertSecret($secretBytes);
        $this->saveField($this->key($userId), 'secret', base64_encode($secretBytes));
    }

    public function getSecret(string $userId): ?string
    {
        self::assertUserId($userId);
        $encoded = $this->redis->hget($this->key($userId), 'secret');

        if ($encoded === null) {
            return null;
        }

        return self::decodeSecret($encoded);
    }

    public function getEnabledSecret(string $userId): ?string
    {
        self::assertUserId($userId);
        $values = $this->redis->hmget($this->key($userId), 'enabled', 'secret');

        if (($values[0] ?? null) !== '1') {
            return null;
        }

        $encoded = $values[1] ?? null;

        if ($encoded === null) {
            return null;
        }

        return self::decodeSecret($encoded);
    }

    public function storePendingSecret(string $userId, string $secretBytes): void
    {
        self::assertUserId($userId);
        self::assertSecret($secretBytes);
        $this->saveField($this->key($userId), 'pending_secret', base64_encode($secretBytes));
    }

    public function getPendingSecret(string $userId): ?string
    {
        self::assertUserId($userId);
        $encoded = $this->redis->hget($this->key($userId), 'pending_secret');

        if ($encoded === null) {
            return null;
        }

        return self::decodeSecret($encoded);
    }

    public function clearPendingSecret(string $userId): void
    {
        self::assertUserId($userId);
        $this->clearField($this->key($userId), 'pending_secret');
    }

    public function storePendingRecoveryCodes(string $userId, array $hashedCodes): void
    {
        self::assertUserId($userId);
        $normalized = self::normalizeHashes($hashedCodes);
        $key = $this->key($userId);

        if ($normalized === []) {
            $this->clearField($key, 'pending_recovery_codes');

            return;
        }

        try {
            $payload = json_encode($normalized, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new TwoFactorException('Unable to encode pending recovery codes.', 0, $error);
        }

        $this->saveField($key, 'pending_recovery_codes', $payload);
    }

    public function getPendingRecoveryCodes(string $userId): array
    {
        self::assertUserId($userId);
        $payload = $this->redis->hget($this->key($userId), 'pending_recovery_codes');

        if ($payload === null) {
            return [];
        }

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new TwoFactorException('Stored pending recovery codes are corrupted.', 0, $error);
        }

        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new TwoFactorException('Stored pending recovery codes are corrupted.');
        }

        foreach ($decoded as $hash) {
            if (!is_string($hash) || $hash === '') {
                throw new TwoFactorException('Stored pending recovery codes are corrupted.');
            }
        }

        return $decoded;
    }

    public function clearPendingRecoveryCodes(string $userId): void
    {
        self::assertUserId($userId);
        $this->clearField($this->key($userId), 'pending_recovery_codes');
    }

    public function enable(string $userId): void
    {
        self::assertUserId($userId);
        $result = $this->redis->eval(self::ENABLE_SCRIPT, [$this->key($userId)], [(string) $this->now()]);

        if ((int) $result !== 1) {
            throw new TwoFactorException('Cannot enable two-factor authentication without a stored secret.');
        }
    }

    public function disable(string $userId): void
    {
        self::assertUserId($userId);
        $this->redis->eval(self::DISABLE_SCRIPT, [$this->key($userId)], [(string) $this->now()]);
    }

    public function isEnabled(string $userId): bool
    {
        self::assertUserId($userId);

        return $this->redis->hget($this->key($userId), 'enabled') === '1';
    }

    public function delete(string $userId): void
    {
        self::assertUserId($userId);
        $this->redis->del($this->key($userId));
    }

    private function saveField(string $key, string $field, string $value): void
    {
        $this->redis->eval(
            self::SAVE_FIELD_SCRIPT,
            [$key],
            [$field, $value, (string) $this->now()],
        );
    }

    private function clearField(string $key, string $field): void
    {
        $this->redis->eval(
            self::CLEAR_FIELD_SCRIPT,
            [$key],
            [$field, (string) $this->now()],
        );
    }

    private function key(string $userId): string
    {
        return $this->prefix . $userId;
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private static function decodeSecret(string $encoded): string
    {
        $decoded = base64_decode($encoded, true);

        if ($decoded === false || $decoded === '') {
            throw new TwoFactorException('Stored two-factor secret is corrupted.');
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $hashedCodes
     * @return list<string>
     */
    private static function normalizeHashes(array $hashedCodes): array
    {
        if (!array_is_list($hashedCodes)) {
            throw new InvalidArgumentException('Hashed recovery codes must be a list.');
        }

        foreach ($hashedCodes as $hash) {
            if (!is_string($hash) || $hash === '') {
                throw new InvalidArgumentException('Hashed recovery codes must be non-empty strings.');
            }
        }

        return $hashedCodes;
    }

    private static function assertUserId(string $userId): void
    {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new InvalidArgumentException('User ID must be a non-empty string without null bytes.');
        }
    }

    private static function assertSecret(string $secretBytes): void
    {
        if ($secretBytes === '') {
            throw new InvalidArgumentException('Two-factor secret must not be empty.');
        }
    }
}
