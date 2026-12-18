<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store\Redis;

use Closure;
use Renesans\OAuth2\Server\Model\PushedAuthorizationRequest;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\PushedAuthorizationRequestStoreInterface;
use Renesans\OAuth2\Server\Store\StoreException;
use Renesans\Redis\RedisClient;

final class RedisPushedAuthorizationRequestStore extends AbstractRedisStore implements PushedAuthorizationRequestStoreInterface
{
    private const string CONSUME_SCRIPT = <<<'LUA'
local data = redis.call('GET', KEYS[1])
if data then
    redis.call('DEL', KEYS[1])
end
return data
LUA;

    private readonly string $parPrefix;

    public function __construct(
        RedisClient $redis,
        string $prefix = 'renesans:oauth2:',
        ?Closure $clock = null,
    ) {
        parent::__construct($redis, $prefix, $clock);
        $this->parPrefix = $prefix . 'par:';
    }

    public function save(PushedAuthorizationRequest $request): void
    {
        $ttl = $request->expiresAt - $this->now();

        if ($ttl <= 0) {
            $this->delete($request->requestUri);

            return;
        }

        $key = $this->parPrefix . TokenGenerator::hash($request->requestUri);
        $payload = Payload::encode([
            'requestUri' => $request->requestUri,
            'clientId' => $request->clientId,
            'parameters' => $request->parameters,
            'expiresAt' => $request->expiresAt,
            'createdAt' => $request->createdAt,
        ]);

        $this->execute(
            fn (): bool => $this->redis->setex($key, $ttl, $payload),
            'Failed to save OAuth2 pushed authorization request in Redis',
        );
    }

    public function find(string $requestUri): ?PushedAuthorizationRequest
    {
        if ($requestUri === '') {
            return null;
        }

        return $this->execute(function () use ($requestUri): ?PushedAuthorizationRequest {
            $key = $this->parPrefix . TokenGenerator::hash($requestUri);
            $raw = $this->redis->get($key);

            if (!is_string($raw)) {
                return null;
            }

            $request = $this->decode($raw);

            if ($request === null || $request->isExpired($this->now())) {
                $this->redis->del($key);

                return null;
            }

            return $request;
        }, 'Failed to find OAuth2 pushed authorization request in Redis');
    }

    public function consume(string $requestUri): ?PushedAuthorizationRequest
    {
        if ($requestUri === '') {
            return null;
        }

        return $this->execute(function () use ($requestUri): ?PushedAuthorizationRequest {
            $key = $this->parPrefix . TokenGenerator::hash($requestUri);
            $raw = $this->redis->eval(self::CONSUME_SCRIPT, [$key], []);

            if (!is_string($raw)) {
                return null;
            }

            $decoded = $this->decode($raw);

            if ($decoded === null || $decoded->isExpired($this->now())) {
                return null;
            }

            return $decoded;
        }, 'Failed to consume OAuth2 pushed authorization request in Redis');
    }

    public function delete(string $requestUri): void
    {
        if ($requestUri === '') {
            return;
        }

        $key = $this->parPrefix . TokenGenerator::hash($requestUri);
        $this->execute(
            fn (): int => $this->redis->del($key),
            'Failed to delete OAuth2 pushed authorization request from Redis',
        );
    }

    public function purge(): void
    {
        $this->execute(function (): void {
            $now = $this->now();

            foreach ($this->scanKeys('par:') as $key) {
                $raw = $this->redis->get($key);
                $request = is_string($raw) ? $this->decode($raw) : null;

                if ($request === null || $request->isExpired($now)) {
                    $this->redis->del($key);
                }
            }
        }, 'Failed to purge OAuth2 pushed authorization requests in Redis');
    }

    public function count(): int
    {
        $this->purge();

        return $this->execute(
            fn (): int => $this->scanCount('par:'),
            'Failed to count OAuth2 pushed authorization requests in Redis',
        );
    }

    private function decode(string $raw): ?PushedAuthorizationRequest
    {
        $data = Payload::decode($raw);

        if ($data === null) {
            return null;
        }

        $parametersRaw = $data['parameters'] ?? null;

        if (!is_array($parametersRaw)) {
            return null;
        }

        $parameters = [];

        foreach ($parametersRaw as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                return null;
            }

            $parameters[$name] = $value;
        }

        try {
            return new PushedAuthorizationRequest(
                requestUri: Payload::string($data, 'requestUri'),
                clientId: Payload::string($data, 'clientId'),
                parameters: $parameters,
                expiresAt: Payload::int($data, 'expiresAt'),
                createdAt: Payload::int($data, 'createdAt'),
            );
        } catch (StoreException|\InvalidArgumentException) {
            return null;
        }
    }
}
