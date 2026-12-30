<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;
use JsonException;
use Renesans\Redis\RedisClient;

final class RedisRecoveryCodeStore implements RecoveryCodeStoreInterface
{
    private const int MAX_CONSUME_ATTEMPTS = 1000;

    private const string CONSUME_SCRIPT = <<<'LUA'
local current = redis.call('GET', KEYS[1])
if not current then
    return 0
end
if current ~= ARGV[1] then
    return 0
end
if ARGV[2] == '' then
    redis.call('DEL', KEYS[1])
else
    redis.call('SET', KEYS[1], ARGV[2])
end
return 1
LUA;

    private readonly string $prefix;

    public function __construct(
        private readonly RedisClient $redis,
        private readonly RecoveryCodeManager $manager,
        string $prefix = 'renesans:recovery_codes:',
    ) {
        if ($prefix === '' || str_contains($prefix, "\0")) {
            throw new InvalidArgumentException('Redis recovery code prefix must be a non-empty string without null bytes.');
        }

        $this->prefix = $prefix;
    }

    public function store(string $userId, array $hashedCodes): void
    {
        self::assertUserId($userId);
        $normalized = self::normalizeHashes($hashedCodes);
        $this->write($this->key($userId), $normalized);
    }

    public function get(string $userId): array
    {
        self::assertUserId($userId);
        $raw = $this->redis->get($this->key($userId));

        if ($raw === null) {
            return [];
        }

        return self::decode($raw);
    }

    public function consume(string $userId, string $code): bool
    {
        self::assertUserId($userId);
        $key = $this->key($userId);

        for ($attempt = 0; $attempt < self::MAX_CONSUME_ATTEMPTS; $attempt++) {
            $raw = $this->redis->get($key);

            if ($raw === null) {
                return false;
            }

            $hashes = self::decode($raw);

            if ($hashes === []) {
                return false;
            }

            $remaining = $this->manager->verifyAndConsume($code, $hashes);

            if ($remaining === null) {
                return false;
            }

            $remainingPayload = $remaining === [] ? '' : self::encode($remaining);
            $consumed = $this->redis->eval(
                self::CONSUME_SCRIPT,
                [$key],
                [$raw, $remainingPayload],
            );

            if ((int) $consumed === 1) {
                return true;
            }
        }

        throw new RecoveryCodeException('Unable to consume recovery code due to concurrent updates.');
    }

    public function count(string $userId): int
    {
        self::assertUserId($userId);
        $raw = $this->redis->get($this->key($userId));

        if ($raw === null) {
            return 0;
        }

        return count(self::decode($raw));
    }

    public function regenerate(string $userId, ?int $count = null): RecoveryCodesResult
    {
        self::assertUserId($userId);
        $result = $this->manager->generate($count);
        $this->write($this->key($userId), $result->hashedCodes);

        return $result;
    }

    public function clear(string $userId): void
    {
        self::assertUserId($userId);
        $this->redis->del($this->key($userId));
    }

    public function has(string $userId): bool
    {
        return $this->count($userId) > 0;
    }

    /**
     * @param list<string> $hashes
     */
    private function write(string $key, array $hashes): void
    {
        if ($hashes === []) {
            $this->redis->del($key);

            return;
        }

        $this->redis->set($key, self::encode($hashes));
    }

    private function key(string $userId): string
    {
        return $this->prefix . $userId;
    }

    /**
     * @param list<string> $hashes
     */
    private static function encode(array $hashes): string
    {
        try {
            return json_encode($hashes, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RecoveryCodeException('Unable to encode recovery codes.', 0, $error);
        }
    }

    /**
     * @return list<string>
     */
    private static function decode(string $raw): array
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RecoveryCodeException('Stored recovery codes are corrupted.', 0, $error);
        }

        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new RecoveryCodeException('Stored recovery codes are corrupted.');
        }

        foreach ($decoded as $hash) {
            if (!is_string($hash) || $hash === '') {
                throw new RecoveryCodeException('Stored recovery codes are corrupted.');
            }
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
}
