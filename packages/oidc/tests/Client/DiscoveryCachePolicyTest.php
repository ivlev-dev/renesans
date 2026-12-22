<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Client;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\PolicyAwareDiscoveryCacheInterface;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Client\RedisDiscoveryCache;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;

final class DiscoveryCachePolicyTest extends OidcTestCase
{
    #[Test]
    public function redisGetRejectsEntryWithExpandedAllowedHostsByDefault(): void
    {
        $issuer = 'https://op.example.com';
        $raw = $this->encodeEntry($issuer, [
            'token_endpoint' => 'https://api.example.com/token',
        ], ['api.example.com'], false);
        [$cache, $commands] = $this->createFakeRedisCache($raw);

        $result = $cache->get($issuer, $this->now);

        self::assertNull($result);
        self::assertSame(['GET', 'DEL'], $commands->names);
    }

    #[Test]
    public function redisGetForPolicyAcceptsEntryOnlyWhenCurrentPolicyMatches(): void
    {
        $issuer = 'https://op.example.com';
        $raw = $this->encodeEntry($issuer, [
            'token_endpoint' => 'https://api.example.com/token',
        ], ['api.example.com'], false);
        [$cache, $commands] = $this->createFakeRedisCache($raw);

        $result = $cache->getForPolicy($issuer, ['api.example.com'], false, $this->now);

        self::assertInstanceOf(ProviderMetadata::class, $result);
        self::assertSame('https://api.example.com/token', $result->tokenEndpoint);
        self::assertSame(['api.example.com'], $result->allowedEndpointHosts);
        self::assertFalse($result->allowInsecureHttp);
        self::assertSame(['GET'], $commands->names);
    }

    #[Test]
    public function redisGetRejectsInsecureHttpEntryUnlessCurrentPolicyAllowsIt(): void
    {
        $issuer = 'http://localhost:8080';
        $raw = $this->encodeEntry($issuer, [
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'jwks_uri' => $issuer . '/jwks',
        ], [], true);

        [$strictCache, $strictCommands] = $this->createFakeRedisCache($raw);
        self::assertNull($strictCache->get($issuer, $this->now));
        self::assertSame(['GET', 'DEL'], $strictCommands->names);

        [$devCache, $devCommands] = $this->createFakeRedisCache($raw);
        $metadata = $devCache->getForPolicy($issuer, [], true, $this->now);
        self::assertInstanceOf(ProviderMetadata::class, $metadata);
        self::assertTrue($metadata->allowInsecureHttp);
        self::assertSame($issuer . '/token', $metadata->tokenEndpoint);
        self::assertSame(['GET'], $devCommands->names);
    }

    #[Test]
    public function discoveryClientPassesCurrentPolicyToPolicyAwareCache(): void
    {
        $seen = new \stdClass();
        $seen->calls = [];
        $seen->metadata = null;
        $cache = new class ($seen) implements PolicyAwareDiscoveryCacheInterface {
            public function __construct(private readonly \stdClass $seen)
            {
            }

            public function get(string $issuer, ?int $now = null): ?ProviderMetadata
            {
                $this->seen->calls[] = ['get', $issuer, $now];

                return null;
            }

            public function getForPolicy(
                string $issuer,
                array $allowedEndpointHosts,
                bool $allowInsecureHttp,
                ?int $now = null,
            ): ?ProviderMetadata {
                $this->seen->calls[] = ['getForPolicy', $issuer, $allowedEndpointHosts, $allowInsecureHttp, $now];

                return null;
            }

            public function set(string $issuer, ProviderMetadata $metadata, ?int $expiresAt = null): void
            {
                $this->seen->metadata = $metadata;
            }

            public function delete(string $issuer): void
            {
            }
        };
        $http = new FakeHttpClient();
        $http->enqueue($this->jsonResponse([
            'issuer' => 'https://op.example.com',
            'authorization_endpoint' => 'https://op.example.com/authorize',
            'token_endpoint' => 'https://api.example.com/token',
            'jwks_uri' => 'https://op.example.com/jwks',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ]));
        $discovery = new DiscoveryClient(
            $http,
            $cache,
            $this->clock(),
            allowedEndpointHosts: ['api.example.com'],
        );

        $metadata = $discovery->discover('https://op.example.com');
        self::assertSame('https://api.example.com/token', $metadata->tokenEndpoint);
        self::assertSame(
            [['getForPolicy', 'https://op.example.com', ['api.example.com'], false, $this->now]],
            $seen->calls,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<array-key, mixed> $allowedEndpointHosts
     */
    private function encodeEntry(
        string $issuer,
        array $overrides,
        array $allowedEndpointHosts,
        bool $allowInsecureHttp,
    ): string {
        $data = array_merge([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'jwks_uri' => $issuer . '/jwks',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ], $overrides);

        return json_encode([
            'issuer' => $issuer,
            'metadata' => $data,
            'allowed_endpoint_hosts' => $allowedEndpointHosts,
            'allow_insecure_http' => $allowInsecureHttp,
            'expires_at' => $this->now + 60,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{0: RedisDiscoveryCache, 1: \stdClass}
     */
    private function createFakeRedisCache(string $raw): array
    {
        $client = new RedisClient(new RedisOptions(host: '127.0.0.1', tls: false));
        $commands = new \stdClass();
        $commands->names = [];
        $client->setCommandWrapper(static function (string $command, callable $operation) use ($commands, $raw): mixed {
            $commands->names[] = $command;

            return match ($command) {
                'GET' => $raw,
                'DEL' => 1,
                'SETEX' => 'OK',
                default => throw new \LogicException('Unexpected Redis command: ' . $command),
            };
        });

        return [new RedisDiscoveryCache($client, 'test:discovery:', $this->clock(), 60), $commands];
    }
}
