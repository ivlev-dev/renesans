<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\Jwt\Key\JwkSet;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Jwt\Key\KeySet;
use Renesans\Oidc\Provider\JwkExporter;
use Renesans\Redis\RedisClient;
use Throwable;

final class RedisJwksCache implements JwksCacheInterface, JwksRefreshThrottleInterface
{
    private const int SCAN_COUNT = 200;

    private const int MAX_SCAN_ITERATIONS = 1000000;

    private const int DECODED_CACHE_LIMIT = 64;

    private const string REFRESH_COOLDOWN_SCRIPT = <<<'LUA'
local current = tonumber(redis.call('GET', KEYS[1]) or '0')
if current > tonumber(ARGV[1]) then
    return 0
end
redis.call('SET', KEYS[1], ARGV[2], 'EX', ARGV[3])
return 1
LUA;

    /**
     * @var \WeakMap<KeyInterface, string>|null
     */
    private static ?\WeakMap $exportedKeyCache = null;

    /**
     * @var array<string, array{raw: string, expiresAt: int, keys: KeySet}>
     */
    private array $decodedCache = [];

    private readonly string $prefix;

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:oidc:jwks:',
        ?Closure $clock = null,
        private readonly int $ttlSeconds = 3600,
    ) {
        if (trim($prefix) === '') {
            throw new InvalidArgumentException('Redis JWKS cache prefix must not be empty');
        }

        if ($this->ttlSeconds < 1) {
            throw new InvalidArgumentException('JWKS cache TTL must be positive');
        }

        $this->prefix = $prefix;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function get(string $jwksUri, ?int $now = null): ?KeySet
    {
        $key = $this->redisKey($jwksUri);
        $raw = $this->redis->get($key);

        if ($raw === null) {
            unset($this->decodedCache[$key]);

            return null;
        }

        $current = $now ?? $this->now();
        $cached = $this->decodedCache[$key] ?? null;

        if ($cached !== null && $cached['raw'] === $raw) {
            if ($cached['expiresAt'] <= $current) {
                unset($this->decodedCache[$key]);
                $this->redis->del($key);

                return null;
            }

            return $cached['keys'];
        }

        $entry = $this->decode($raw, $jwksUri);

        if ($entry === null || $entry['expiresAt'] <= $current) {
            unset($this->decodedCache[$key]);
            $this->redis->del($key);

            return null;
        }

        try {
            $keys = JwkSet::fromArray(['keys' => $entry['keys']])->toKeySet();
        } catch (Throwable) {
            unset($this->decodedCache[$key]);
            $this->redis->del($key);

            return null;
        }

        if ($keys->count() === 0) {
            unset($this->decodedCache[$key]);
            $this->redis->del($key);

            return null;
        }

        $this->remember($key, $raw, $entry['expiresAt'], $keys);

        return $keys;
    }

    public function set(string $jwksUri, KeySet $keys, ?int $expiresAt = null): void
    {
        $key = $this->redisKey($jwksUri);
        $now = $this->now();
        $expiry = $expiresAt ?? $now + $this->ttlSeconds;
        $remaining = $expiry - $now;

        if ($remaining <= 0) {
            unset($this->decodedCache[$key]);
            $this->redis->del($key);

            return;
        }

        $this->redis->setex($key, $remaining, $this->encodePayload($jwksUri, $keys, $expiry));
        unset($this->decodedCache[$key]);
    }

    public function delete(string $jwksUri): void
    {
        $key = $this->redisKey($jwksUri);
        unset($this->decodedCache[$key]);
        $this->redis->del($key, $this->cooldownKey($jwksUri));
    }

    public function reserveRefresh(string $jwksUri, int $now, int $cooldownSeconds): bool
    {
        if ($cooldownSeconds <= 0) {
            return true;
        }

        $blockedUntil = $now + $cooldownSeconds;
        $result = $this->redis->eval(
            self::REFRESH_COOLDOWN_SCRIPT,
            [$this->cooldownKey($jwksUri)],
            [(string) $now, (string) $blockedUntil, (string) $cooldownSeconds],
        );

        return $result === 1 || $result === '1' || $result === true;
    }

    public function clear(): void
    {
        $pattern = $this->globPattern();
        $cursor = '0';
        $iterations = 0;

        do {
            $response = $this->redis->command('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT);

            if (
                !is_array($response)
                || !array_key_exists(0, $response)
                || !array_key_exists(1, $response)
                || !is_array($response[1])
            ) {
                throw new InvalidArgumentException('Redis SCAN returned an unexpected response');
            }

            $cursorRaw = $response[0];

            if (!is_string($cursorRaw) && !is_int($cursorRaw)) {
                throw new InvalidArgumentException('Redis SCAN returned an unexpected cursor');
            }

            $cursor = (string) $cursorRaw;
            $keys = [];

            foreach ($response[1] as $key) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
            }

            if ($keys !== []) {
                $this->redis->del(...$keys);
            }

            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new InvalidArgumentException('Redis SCAN exceeded the maximum number of iterations');
            }
        } while ($cursor !== '0');

        $this->decodedCache = [];
    }

    private function encodePayload(string $jwksUri, KeySet $keys, int $expiry): string
    {
        if (self::$exportedKeyCache === null) {
            self::$exportedKeyCache = new \WeakMap();
        }

        $exported = [];

        foreach ($keys->keys() as $key) {
            $encoded = self::$exportedKeyCache[$key] ?? null;

            if (!is_string($encoded)) {
                $encoded = json_encode(JwkExporter::export($key, includeDefaultAlgorithm: false), JSON_THROW_ON_ERROR);
                self::$exportedKeyCache[$key] = $encoded;
            }

            $exported[] = $encoded;
        }

        return '{"jwks_uri":' . json_encode($jwksUri, JSON_THROW_ON_ERROR)
            . ',"keys":[' . implode(',', $exported) . ']'
            . ',"expires_at":' . $expiry . '}';
    }

    private function remember(string $key, string $raw, int $expiresAt, KeySet $keys): void
    {
        if (count($this->decodedCache) >= self::DECODED_CACHE_LIMIT && !isset($this->decodedCache[$key])) {
            $this->decodedCache = array_slice($this->decodedCache, 1, null, true);
        }

        $this->decodedCache[$key] = [
            'raw' => $raw,
            'expiresAt' => $expiresAt,
            'keys' => $keys,
        ];
    }

    /**
     * @return array{keys: array<array-key, mixed>, expiresAt: int}|null
     */
    private function decode(string $payload, string $expectedJwksUri): ?array
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $jwksUri = $decoded['jwks_uri'] ?? null;
        $expiresAt = $decoded['expires_at'] ?? null;
        $rawKeys = $decoded['keys'] ?? null;

        if (!is_string($jwksUri) || $jwksUri !== $expectedJwksUri) {
            return null;
        }

        if (!is_int($expiresAt)) {
            return null;
        }

        if (!is_array($rawKeys) || $rawKeys === []) {
            return null;
        }

        foreach ($rawKeys as $rawKey) {
            if (!is_array($rawKey) || (array_is_list($rawKey) && $rawKey !== [])) {
                return null;
            }

            foreach ($rawKey as $name => $_) {
                if (!is_string($name)) {
                    return null;
                }
            }
        }

        return [
            'keys' => $rawKeys,
            'expiresAt' => $expiresAt,
        ];
    }

    private function redisKey(string $jwksUri): string
    {
        return $this->prefix . $jwksUri;
    }

    private function cooldownKey(string $jwksUri): string
    {
        return $this->prefix . 'refresh-cooldown:' . hash('sha256', $jwksUri);
    }

    private function globPattern(): string
    {
        $escaped = '';

        foreach (str_split($this->prefix) as $character) {
            if (in_array($character, ['*', '?', '[', ']', '\\'], true)) {
                $escaped .= '\\';
            }

            $escaped .= $character;
        }

        return $escaped . '*';
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
