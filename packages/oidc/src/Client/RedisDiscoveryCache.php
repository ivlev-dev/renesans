<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\Redis\RedisClient;
use Throwable;

final class RedisDiscoveryCache implements PolicyAwareDiscoveryCacheInterface
{
    private const int SCAN_COUNT = 200;

    private const int MAX_SCAN_ITERATIONS = 1000000;

    private const int DECODED_CACHE_LIMIT = 128;

    /**
     * @var \WeakMap<ProviderMetadata, string>|null
     */
    private static ?\WeakMap $bodyCache = null;

    /**
     * @var array<string, array{raw: string, expiresAt: int, entry: array{
     *     issuer: string,
     *     metadata: array<string, mixed>,
     *     expiresAt: int,
     *     allowedEndpointHosts: array<array-key, mixed>,
     *     allowInsecureHttp: bool
     * }}>
     */
    private array $decodedCache = [];

    /**
     * @var array<string, ProviderMetadata>
     */
    private array $validatedMetadata = [];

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
        string $prefix = 'renesans:oidc:discovery:',
        ?Closure $clock = null,
        private readonly int $ttlSeconds = 3600,
    ) {
        if (trim($prefix) === '') {
            throw new InvalidArgumentException('Redis discovery cache prefix must not be empty');
        }

        if ($this->ttlSeconds < 1) {
            throw new InvalidArgumentException('Discovery cache TTL must be positive');
        }

        $this->prefix = $prefix;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function get(string $issuer, ?int $now = null): ?ProviderMetadata
    {
        return $this->getForPolicy($issuer, [], false, $now);
    }

    /**
     * Returns metadata only when its issuer matches the key and every endpoint
     * satisfies the caller's current policy. Policy fields stored in the cache
     * entry are ignored, so a poisoned entry with an expanded allowlist or
     * allowInsecureHttp=true is rejected (and deleted) by default.
     *
     * @param array<array-key, mixed> $allowedEndpointHosts
     */
    public function getForPolicy(
        string $issuer,
        array $allowedEndpointHosts,
        bool $allowInsecureHttp,
        ?int $now = null,
    ): ?ProviderMetadata {
        $normalized = rtrim($issuer, '/');
        $key = $this->redisKey($normalized);
        $raw = $this->redis->get($key);

        if ($raw === null) {
            unset($this->decodedCache[$key]);

            return null;
        }

        $current = $now ?? $this->now();
        $policyKey = hash('sha256', serialize([$allowedEndpointHosts, $allowInsecureHttp]));
        $validatedKey = $key . "\0" . hash('sha256', $raw) . "\0" . $policyKey;
        $validated = $this->validatedMetadata[$validatedKey] ?? null;
        $cached = $this->decodedCache[$key] ?? null;

        if ($cached !== null && $cached['raw'] === $raw) {
            if ($cached['expiresAt'] <= $current) {
                unset($this->decodedCache[$key]);
                $this->redis->del($key);

                return null;
            }

            $entry = $cached['entry'];
        } else {
            $entry = $this->decode($raw);

            if ($entry === null || $entry['expiresAt'] <= $current) {
                unset($this->decodedCache[$key]);
                $this->redis->del($key);

                return null;
            }

            $this->remember($key, $raw, $entry);
        }

        if (rtrim($entry['issuer'], '/') !== $normalized) {
            unset($this->decodedCache[$key]);
            $this->redis->del($key);

            return null;
        }

        if ($validated !== null) {
            return $validated;
        }

        try {
            $metadata = ProviderMetadata::fromArray(
                $entry['metadata'],
                $entry['issuer'],
                $allowedEndpointHosts,
                $allowInsecureHttp,
            );
        } catch (Throwable) {
            unset($this->decodedCache[$key]);
            $this->redis->del($key);

            return null;
        }

        if (count($this->validatedMetadata) >= self::DECODED_CACHE_LIMIT) {
            $this->validatedMetadata = array_slice($this->validatedMetadata, 1, null, true);
        }

        $this->validatedMetadata[$validatedKey] = $metadata;

        return $metadata;
    }

    public function set(string $issuer, ProviderMetadata $metadata, ?int $expiresAt = null): void
    {
        $normalized = rtrim($issuer, '/');
        $key = $this->redisKey($normalized);
        $now = $this->now();
        $expiry = $expiresAt ?? $now + $this->ttlSeconds;
        $remaining = $expiry - $now;

        if ($remaining <= 0) {
            unset($this->decodedCache[$key]);
            $this->redis->del($key);

            return;
        }

        $this->redis->setex($key, $remaining, $this->encodePayload($metadata, $expiry));
        unset($this->decodedCache[$key]);
        $this->validatedMetadata = [];
    }

    public function delete(string $issuer): void
    {
        $key = $this->redisKey(rtrim($issuer, '/'));
        unset($this->decodedCache[$key]);
        $this->validatedMetadata = [];
        $this->redis->del($key);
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
        $this->validatedMetadata = [];
    }

    private function encodePayload(ProviderMetadata $metadata, int $expiry): string
    {
        if (self::$bodyCache === null) {
            self::$bodyCache = new \WeakMap();
        }

        $body = self::$bodyCache[$metadata] ?? null;

        if (!is_string($body)) {
            $body = json_encode([
                'issuer' => $metadata->issuer,
                'metadata' => $metadata->toArray(),
                'allowed_endpoint_hosts' => $metadata->allowedEndpointHosts,
                'allow_insecure_http' => $metadata->allowInsecureHttp,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            self::$bodyCache[$metadata] = $body;
        }

        return substr($body, 0, -1) . ',"expires_at":' . $expiry . '}';
    }

    /**
     * @param array{
     *     issuer: string,
     *     metadata: array<string, mixed>,
     *     expiresAt: int,
     *     allowedEndpointHosts: array<array-key, mixed>,
     *     allowInsecureHttp: bool
     * } $entry
     */
    private function remember(string $key, string $raw, array $entry): void
    {
        if (count($this->decodedCache) >= self::DECODED_CACHE_LIMIT && !isset($this->decodedCache[$key])) {
            $this->decodedCache = array_slice($this->decodedCache, 1, null, true);
        }

        $this->decodedCache[$key] = [
            'raw' => $raw,
            'expiresAt' => $entry['expiresAt'],
            'entry' => $entry,
        ];
    }

    /**
     * @return array{
     *     issuer: string,
     *     metadata: array<string, mixed>,
     *     expiresAt: int,
     *     allowedEndpointHosts: array<array-key, mixed>,
     *     allowInsecureHttp: bool
     * }|null
     */
    private function decode(string $payload): ?array
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $issuer = $decoded['issuer'] ?? null;
        $metadata = $decoded['metadata'] ?? null;
        $expiresAt = $decoded['expires_at'] ?? null;
        $allowedEndpointHosts = $decoded['allowed_endpoint_hosts'] ?? [];
        $allowInsecureHttp = $decoded['allow_insecure_http'] ?? false;

        if (!is_string($issuer) || trim($issuer) === '') {
            return null;
        }

        if (!is_int($expiresAt)) {
            return null;
        }

        if (!is_array($allowedEndpointHosts)) {
            return null;
        }

        if (!is_bool($allowInsecureHttp)) {
            return null;
        }

        if (!is_array($metadata) || (array_is_list($metadata) && $metadata !== [])) {
            return null;
        }

        foreach ($metadata as $name => $_) {
            if (!is_string($name)) {
                return null;
            }
        }

        /** @var array<string, mixed> $metadata */
        return [
            'issuer' => $issuer,
            'metadata' => $metadata,
            'expiresAt' => $expiresAt,
            'allowedEndpointHosts' => $allowedEndpointHosts,
            'allowInsecureHttp' => $allowInsecureHttp,
        ];
    }

    private function redisKey(string $issuer): string
    {
        return $this->prefix . $issuer;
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
