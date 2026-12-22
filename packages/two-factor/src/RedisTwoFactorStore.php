<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\Redis\RedisClient;
use Renesans\TwoFactor\Internal\RedisClientTwoFactorBackend;
use Renesans\TwoFactor\Internal\RedisTwoFactorBackendInterface;
use Renesans\TwoFactor\Internal\SecretCipher;
use Renesans\TwoFactor\Internal\VerificationStoreInterface;

final class RedisTwoFactorStore implements TwoFactorStoreInterface, VerificationStoreInterface
{
    private readonly RedisTwoFactorBackendInterface $redis;

    private readonly SecretCipher $cipher;

    private readonly Closure $clock;

    private readonly string $prefix;

    /**
     * @param (Closure(): int)|null $clock
     * @param (callable(string, string): string)|null $encrypt Encrypts (plaintext, AAD) -> ciphertext.
     * @param (callable(string, string): string)|null $decrypt Decrypts (ciphertext, AAD) -> plaintext.
     *
     * Both callbacks are required to store or read TOTP secrets. Pass callbacks backed by
     * Renesans\Encryption\Encrypter (or another AEAD implementation) with a key stored outside
     * Redis. Without callbacks secret operations fail closed instead of storing plaintext.
     */
    public function __construct(
        RedisClient|RedisTwoFactorBackendInterface $redis,
        string $prefix = 'renesans:two_factor:',
        ?Closure $clock = null,
        ?callable $encrypt = null,
        ?callable $decrypt = null,
    ) {
        if ($prefix === '' || str_contains($prefix, "\0")) {
            throw new InvalidArgumentException('Redis two-factor prefix must be a non-empty string without null bytes.');
        }

        $this->redis = $redis instanceof RedisClient ? new RedisClientTwoFactorBackend($redis) : $redis;
        $this->cipher = new SecretCipher($encrypt, $decrypt);
        $this->prefix = $prefix;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function storeSecret(string $userId, string $secretBytes): void
    {
        self::assertUserId($userId);
        self::assertSecret($secretBytes);
        $this->saveField(
            $this->key($userId),
            'secret',
            $this->cipher->seal($secretBytes, $userId, 'secret'),
        );
    }

    public function getSecret(string $userId): ?string
    {
        self::assertUserId($userId);
        $stored = $this->redis->hget($this->key($userId), 'secret');

        if ($stored === null) {
            return null;
        }

        return $this->cipher->open($stored, $userId, 'secret');
    }

    public function getEnabledSecret(string $userId): ?string
    {
        self::assertUserId($userId);
        $values = $this->redis->hmget($this->key($userId), 'enabled', 'secret');

        if (($values[0] ?? null) !== '1') {
            return null;
        }

        $stored = $values[1] ?? null;

        if ($stored === null) {
            return null;
        }

        return $this->cipher->open($stored, $userId, 'secret');
    }

    public function storePendingSecret(string $userId, string $secretBytes): void
    {
        self::assertUserId($userId);
        self::assertSecret($secretBytes);
        $this->saveField(
            $this->key($userId),
            'pending_secret',
            $this->cipher->seal($secretBytes, $userId, 'pending_secret'),
        );
    }

    public function getPendingSecret(string $userId): ?string
    {
        self::assertUserId($userId);
        $stored = $this->redis->hget($this->key($userId), 'pending_secret');

        if ($stored === null) {
            return null;
        }

        return $this->cipher->open($stored, $userId, 'pending_secret');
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

        if (!$this->redis->enable($this->key($userId), $this->now())) {
            throw new TwoFactorException('Cannot enable two-factor authentication without a stored secret.');
        }
    }

    public function disable(string $userId): void
    {
        self::assertUserId($userId);
        $this->redis->disable($this->key($userId), $this->now());
    }

    public function isEnabled(string $userId): bool
    {
        self::assertUserId($userId);

        return $this->redis->hget($this->key($userId), 'enabled') === '1';
    }

    public function delete(string $userId): void
    {
        self::assertUserId($userId);
        $this->redis->delete($this->key($userId));
    }

    private function saveField(string $key, string $field, string $value): void
    {
        $this->redis->saveField($key, $field, $value, $this->now());
    }

    private function clearField(string $key, string $field): void
    {
        $this->redis->clearField($key, $field, $this->now());
    }

    private function key(string $userId): string
    {
        return $this->prefix . $userId;
    }

    private function now(): int
    {
        return ($this->clock)();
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
