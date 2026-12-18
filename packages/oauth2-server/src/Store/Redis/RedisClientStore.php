<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store\Redis;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;
use Renesans\OAuth2\Server\Store\StoreException;
use Renesans\Redis\RedisClient;

final class RedisClientStore extends AbstractRedisStore implements ClientStoreInterface
{
    private const int DECODED_CACHE_LIMIT = 128;

    /**
     * @var \WeakMap<Client, string>|null
     */
    private static ?\WeakMap $payloadCache = null;

    /**
     * @var array<string, array{raw: string, client: Client}>
     */
    private array $decodedCache = [];

    public function __construct(
        RedisClient $redis,
        string $prefix = 'renesans:oauth2:',
        ?Closure $clock = null,
    ) {
        parent::__construct($redis, $prefix, $clock);
    }

    public function save(Client $client): void
    {
        $payload = $this->encodePayload($client);
        $key = $this->key('client:' . $client->clientId);
        $this->execute(
            fn (): mixed => $this->redis->set($key, $payload),
            'Failed to save OAuth2 client in Redis',
        );
        $this->remember($client->clientId, $payload, $client);
    }

    public function addClient(Client $client): void
    {
        $this->save($client);
    }

    public function find(string $clientId): ?Client
    {
        if ($clientId === '') {
            return null;
        }

        return $this->execute(function () use ($clientId): ?Client {
            $key = $this->key('client:' . $clientId);
            $raw = $this->redis->get($key);

            if ($raw === null) {
                unset($this->decodedCache[$clientId]);

                return null;
            }

            $cached = $this->decodedCache[$clientId] ?? null;

            if ($cached !== null && $cached['raw'] === $raw) {
                return $cached['client'];
            }

            $client = $this->decode($raw);

            if ($client === null) {
                unset($this->decodedCache[$clientId]);
                $this->redis->del($key);

                return null;
            }

            $this->remember($clientId, $raw, $client);

            return $client;
        }, 'Failed to find OAuth2 client in Redis');
    }

    public function remove(string $clientId): void
    {
        if ($clientId === '') {
            return;
        }

        unset($this->decodedCache[$clientId]);
        $this->execute(
            fn (): mixed => $this->redis->del($this->key('client:' . $clientId)),
            'Failed to remove OAuth2 client from Redis',
        );
    }

    public function count(): int
    {
        return $this->execute(
            fn (): int => $this->scanCount('client:'),
            'Failed to count OAuth2 clients in Redis',
        );
    }

    private function encodePayload(Client $client): string
    {
        if (self::$payloadCache === null) {
            self::$payloadCache = new \WeakMap();
        }

        $cached = self::$payloadCache[$client] ?? null;

        if (is_string($cached)) {
            return $cached;
        }

        $payload = Payload::encode([
            'clientId' => $client->clientId,
            'name' => $client->name,
            'secretHash' => $client->secretHash,
            'redirectUris' => $client->redirectUris,
            'allowedGrantTypes' => $client->allowedGrantTypes,
            'scopes' => $client->scopeSet()->toArray(),
            'confidential' => $client->confidential,
            'tokenEndpointAuthMethod' => $client->tokenEndpointAuthMethod,
            'requirePushedAuthorizationRequests' => $client->requirePushedAuthorizationRequests,
            'jwks' => $this->encodeJwks($client),
        ]);

        self::$payloadCache[$client] = $payload;

        return $payload;
    }

    private function encodeJwks(Client $client): string
    {
        try {
            return json_encode($client->jwks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new StoreException('Unable to encode OAuth2 client JWKS', 0, $exception);
        }
    }

    private function remember(string $clientId, string $raw, Client $client): void
    {
        if (count($this->decodedCache) >= self::DECODED_CACHE_LIMIT && !isset($this->decodedCache[$clientId])) {
            $this->decodedCache = array_slice($this->decodedCache, 1, null, true);
        }

        $this->decodedCache[$clientId] = ['raw' => $raw, 'client' => $client];
    }

    private function decode(string $raw): ?Client
    {
        $data = Payload::decode($raw);

        if ($data === null) {
            return null;
        }

        try {
            $requirePar = array_key_exists('requirePushedAuthorizationRequests', $data)
                ? Payload::bool($data, 'requirePushedAuthorizationRequests')
                : false;
            $jwksRaw = $data['jwks'] ?? null;
            $jwks = [];

            if ($jwksRaw !== null) {
                if (!is_string($jwksRaw)) {
                    throw new StoreException('OAuth2 client payload field "jwks" must be a JSON string');
                }

                $decodedJwks = json_decode($jwksRaw, true, 512, JSON_THROW_ON_ERROR);

                if (!is_array($decodedJwks)) {
                    throw new StoreException('OAuth2 client payload field "jwks" must be a JSON array');
                }

                foreach ($decodedJwks as $key => $entry) {
                    if (!is_array($entry)) {
                        throw new StoreException('OAuth2 client payload field "jwks" must contain arrays');
                    }

                    if (is_int($key)) {
                        $jwks[] = $entry;
                    } else {
                        $jwks[$key] = $entry;
                    }
                }
            }

            return new Client(
                clientId: Payload::string($data, 'clientId'),
                name: Payload::string($data, 'name'),
                secretHash: Payload::nullableString($data, 'secretHash'),
                redirectUris: Payload::stringList($data, 'redirectUris'),
                allowedGrantTypes: Payload::stringList($data, 'allowedGrantTypes'),
                scopes: Payload::stringList($data, 'scopes'),
                confidential: Payload::bool($data, 'confidential'),
                tokenEndpointAuthMethod: Payload::string($data, 'tokenEndpointAuthMethod'),
                requirePushedAuthorizationRequests: $requirePar,
                jwks: $jwks,
            );
        } catch (StoreException|InvalidArgumentException|JsonException) {
            return null;
        }
    }
}
