<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\Redis\RedisClient;

final class RedisTokenStore implements TokenStoreInterface
{
    private const int DECODED_CACHE_LIMIT = 128;

    /**
     * @var \WeakMap<OAuth2Token, array<string, string>>|null
     */
    private static ?\WeakMap $payloadCache = null;

    /**
     * @var array<string, array{raw: string, token: OAuth2Token}>
     */
    private array $decodedCache = [];

    private readonly string $prefix;

    private readonly ?string $encryptionKey;

    private readonly string $cacheTag;

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:oauth2:token:',
        ?Closure $clock = null,
        private readonly int $refreshTokenTtl = 2592000,
        ?string $encryptionKey = null,
        bool $allowPlaintext = false,
    ) {
        if (trim($prefix) === '') {
            throw new InvalidArgumentException('Redis token prefix must not be empty');
        }

        if ($this->refreshTokenTtl < 1) {
            throw new InvalidArgumentException('Refresh token TTL must be positive');
        }

        SensitivePayloadCipher::validateConfiguration($encryptionKey, $allowPlaintext, 'RedisTokenStore');
        $this->prefix = $prefix;
        $this->encryptionKey = $encryptionKey;
        $this->cacheTag = $encryptionKey === null ? '' : hash('sha256', $encryptionKey);
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function get(string $key = 'default'): ?OAuth2Token
    {
        $storageKey = $this->redisKey($key);
        $raw = $this->redis->get($storageKey);

        if ($raw === null) {
            unset($this->decodedCache[$key]);

            return null;
        }

        $cached = $this->decodedCache[$key] ?? null;

        if ($cached !== null && $cached['raw'] === $raw) {
            return $cached['token'];
        }

        $token = $this->decode($raw);

        if ($token === null) {
            unset($this->decodedCache[$key]);
            $this->redis->del($storageKey);

            return null;
        }

        $this->remember($key, $raw, $token);

        return $token;
    }

    public function save(OAuth2Token $token, string $key = 'default'): void
    {
        $this->validateKey($key);
        $storageKey = $this->redisKey($key);
        $ttl = null;

        if ($token->hasRefreshToken()) {
            $ttl = $this->refreshTokenTtl;
        } elseif ($token->expiresAt !== null) {
            $ttl = $token->expiresAt - $this->now();

            if ($ttl <= 0) {
                unset($this->decodedCache[$key]);
                $this->redis->del($storageKey);

                return;
            }
        }

        $payload = $this->encodePayload($token);

        if ($ttl === null) {
            $this->redis->set($storageKey, $payload);
        } else {
            $this->redis->setex($storageKey, $ttl, $payload);
        }

        $this->remember($key, $payload, $token);
    }

    public function clear(string $key = 'default'): void
    {
        unset($this->decodedCache[$key]);
        $this->redis->del($this->redisKey($key));
    }

    public function has(string $key = 'default'): bool
    {
        return $this->redis->exists($this->redisKey($key)) > 0;
    }

    private function encodePayload(OAuth2Token $token): string
    {
        if (self::$payloadCache === null) {
            self::$payloadCache = new \WeakMap();
        }

        $cached = self::$payloadCache[$token] ?? null;
        $tag = $this->cacheTag;
        $cachedPayload = is_array($cached) ? ($cached[$tag] ?? null) : null;

        if (is_string($cachedPayload)) {
            return $cachedPayload;
        }

        $json = json_encode([
            'access_token' => $token->accessToken,
            'token_type' => $token->tokenType,
            'refresh_token' => $token->refreshToken,
            'expires_at' => $token->expiresAt,
            'scopes' => $token->scopes,
            'raw_response' => $token->rawResponse,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $payload = SensitivePayloadCipher::encode($json, $this->encryptionKey);

        if (!is_array($cached)) {
            $cached = [];
        }

        $cached[$tag] = $payload;
        self::$payloadCache[$token] = $cached;

        return $payload;
    }

    private function remember(string $key, string $raw, OAuth2Token $token): void
    {
        if (count($this->decodedCache) >= self::DECODED_CACHE_LIMIT && !isset($this->decodedCache[$key])) {
            $this->decodedCache = array_slice($this->decodedCache, 1, null, true);
        }

        $this->decodedCache[$key] = ['raw' => $raw, 'token' => $token];
    }

    private function decode(string $payload): ?OAuth2Token
    {
        $plain = SensitivePayloadCipher::decode($payload, $this->encryptionKey);

        if ($plain === null) {
            return null;
        }

        try {
            $decoded = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $accessToken = $decoded['access_token'] ?? null;
        $tokenType = $decoded['token_type'] ?? null;
        $refreshToken = $decoded['refresh_token'] ?? null;
        $expiresAt = $decoded['expires_at'] ?? null;
        $scopes = $decoded['scopes'] ?? null;
        $rawResponse = $decoded['raw_response'] ?? null;

        if (!is_string($accessToken) || trim($accessToken) === '') {
            return null;
        }

        if (!is_string($tokenType) || $tokenType === '') {
            return null;
        }

        if ($refreshToken !== null && !is_string($refreshToken)) {
            return null;
        }

        if ($expiresAt !== null && !is_int($expiresAt)) {
            return null;
        }

        if (!is_array($scopes) || !array_is_list($scopes)) {
            return null;
        }

        foreach ($scopes as $scope) {
            if (!is_string($scope)) {
                return null;
            }
        }

        /** @var list<string> $scopes */
        if ($rawResponse !== null) {
            if (!is_array($rawResponse) || (array_is_list($rawResponse) && $rawResponse !== [])) {
                return null;
            }

            foreach ($rawResponse as $name => $value) {
                if (!is_string($name)) {
                    return null;
                }
            }

            /** @var array<string, mixed> $rawResponse */
        }

        try {
            return new OAuth2Token(
                $accessToken,
                $tokenType,
                $refreshToken,
                $expiresAt,
                $scopes,
                $rawResponse,
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function validateKey(string $key): void
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException('Token store key must not be empty');
        }
    }

    private function redisKey(string $key): string
    {
        return $this->prefix . $key;
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
