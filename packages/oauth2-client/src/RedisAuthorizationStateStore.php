<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\Redis\RedisClient;
use Throwable;

final class RedisAuthorizationStateStore implements PeekableAuthorizationStateStoreInterface
{
    private const string CONSUME_SCRIPT = <<<'LUA'
local value = redis.call('GET', KEYS[1])
if value then
    redis.call('DEL', KEYS[1])
end
return value
LUA;

    private const int SCAN_COUNT = 200;

    private const int MAX_SCAN_ITERATIONS = 1000000;

    private const int CLEANUP_BATCH = 200;

    /**
     * @var \WeakMap<AuthorizationState, array<string, string>>|null
     */
    private static ?\WeakMap $payloadCache = null;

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
        string $prefix = 'renesans:oauth2:state:',
        ?Closure $clock = null,
        private readonly int $ttl = 600,
        ?string $encryptionKey = null,
        bool $allowPlaintext = false,
    ) {
        if (trim($prefix) === '') {
            throw new InvalidArgumentException('Redis state prefix must not be empty');
        }

        if ($ttl <= 0) {
            throw new InvalidArgumentException('State TTL must be positive');
        }

        SensitivePayloadCipher::validateConfiguration($encryptionKey, $allowPlaintext, 'RedisAuthorizationStateStore');
        $this->prefix = $prefix;
        $this->encryptionKey = $encryptionKey;
        $this->cacheTag = $encryptionKey === null ? '' : hash('sha256', $encryptionKey);
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function save(AuthorizationState $state): void
    {
        $now = $this->now();
        $expiresAt = min($state->expiresAt, $state->createdAt + $this->ttl);
        $key = $this->redisKey($state->state);
        $remaining = $expiresAt - $now;

        if ($remaining <= 0) {
            $this->redis->del($key);

            return;
        }

        $this->redis->setex($key, $remaining, $this->encodePayload($state));
    }

    public function peek(string $state, ?int $now = null): ?AuthorizationState
    {
        $key = $this->redisKey($state);
        $raw = $this->redis->get($key);

        if (!is_string($raw)) {
            return null;
        }

        $stored = $this->decode($raw);
        $current = $now ?? $this->now();

        if ($stored === null || $stored->isExpired($current) || $current >= $stored->createdAt + $this->ttl) {
            $this->redis->del($key);

            return null;
        }

        return $stored;
    }

    public function consume(string $state, ?int $now = null): ?AuthorizationState
    {
        $key = $this->redisKey($state);
        $raw = $this->redis->eval(self::CONSUME_SCRIPT, [$key], []);

        if (!is_string($raw)) {
            return null;
        }

        $stored = $this->decode($raw);

        if ($stored === null) {
            return null;
        }

        $current = $now ?? $this->now();

        if ($stored->isExpired($current) || $current >= $stored->createdAt + $this->ttl) {
            return null;
        }

        return $stored;
    }

    public function cleanup(?int $now = null): int
    {
        $current = $now ?? $this->now();
        $pattern = $this->globPattern();
        $cursor = '0';
        $iterations = 0;
        $removed = 0;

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

            foreach (array_chunk($keys, self::CLEANUP_BATCH) as $chunk) {
                $commands = [];

                foreach ($chunk as $key) {
                    $commands[] = ['GET', $key];
                }

                $results = $this->redis->pipeline($commands);
                $deleteKeys = [];

                foreach ($chunk as $index => $key) {
                    $raw = $results[$index] ?? null;

                    if ($raw instanceof Throwable) {
                        throw $raw;
                    }

                    if (!is_string($raw)) {
                        continue;
                    }

                    $stored = $this->decode($raw);

                    if (
                        $stored !== null
                        && !$stored->isExpired($current)
                        && $current < $stored->createdAt + $this->ttl
                    ) {
                        continue;
                    }

                    $deleteKeys[] = $key;
                }

                if ($deleteKeys === []) {
                    continue;
                }

                $deleteCommands = [];

                foreach ($deleteKeys as $key) {
                    $deleteCommands[] = ['DEL', $key];
                }

                $deleteResults = $this->redis->pipeline($deleteCommands);

                foreach ($deleteResults as $result) {
                    if ($result instanceof Throwable) {
                        throw $result;
                    }

                    if (is_int($result)) {
                        $removed += $result;
                    }
                }
            }

            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new InvalidArgumentException('Redis SCAN exceeded the maximum number of iterations');
            }
        } while ($cursor !== '0');

        return $removed;
    }

    private function encodePayload(AuthorizationState $state): string
    {
        if (self::$payloadCache === null) {
            self::$payloadCache = new \WeakMap();
        }

        $cached = self::$payloadCache[$state] ?? null;
        $tag = $this->cacheTag;
        $cachedPayload = is_array($cached) ? ($cached[$tag] ?? null) : null;

        if (is_string($cachedPayload)) {
            return $cachedPayload;
        }

        $json = json_encode([
            'state' => $state->state,
            'code_verifier' => $state->codeVerifier,
            'redirect_uri' => $state->redirectUri,
            'scopes' => $state->scopes,
            'nonce' => $state->nonce,
            'created_at' => $state->createdAt,
            'expires_at' => $state->expiresAt,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $payload = SensitivePayloadCipher::encode($json, $this->encryptionKey);

        if (!is_array($cached)) {
            $cached = [];
        }

        $cached[$tag] = $payload;
        self::$payloadCache[$state] = $cached;

        return $payload;
    }

    private function decode(string $payload): ?AuthorizationState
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

        $state = $decoded['state'] ?? null;
        $codeVerifier = $decoded['code_verifier'] ?? null;
        $redirectUri = $decoded['redirect_uri'] ?? null;
        $scopes = $decoded['scopes'] ?? null;
        $nonce = $decoded['nonce'] ?? null;
        $createdAt = $decoded['created_at'] ?? null;
        $expiresAt = $decoded['expires_at'] ?? null;

        if (!is_string($state) || trim($state) === '') {
            return null;
        }

        if ($codeVerifier !== null && !is_string($codeVerifier)) {
            return null;
        }

        if ($redirectUri !== null && !is_string($redirectUri)) {
            return null;
        }

        if ($nonce !== null && !is_string($nonce)) {
            return null;
        }

        if (!is_int($createdAt) || !is_int($expiresAt)) {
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
        try {
            return new AuthorizationState(
                $state,
                $codeVerifier,
                $redirectUri,
                $scopes,
                $nonce,
                $createdAt,
                $expiresAt,
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function redisKey(string $state): string
    {
        return $this->prefix . $state;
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
