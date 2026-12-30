<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Client;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Client\RedisDiscoveryCache;
use Renesans\Oidc\Tests\Support\RedisOidcTestCase;

final class RedisDiscoveryCacheTest extends RedisOidcTestCase
{
    #[Test]
    public function savesReadsNormalizesIssuerAndStoresTtl(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'discovery:';
        $cache = new RedisDiscoveryCache($client, $prefix, $this->clock(), 60);
        $metadata = $this->providerMetadata([
            'issuer' => 'https://op.example.com/',
            'scopes_supported' => ['openid', 'custom'],
        ]);

        $result = $this->runInCoroutine(function () use ($cache, $client, $prefix, $metadata): array {
            $missing = $cache->get('https://op.example.com');
            $cache->set('https://op.example.com/', $metadata, $this->now + 30);
            $ttl = $client->ttl($prefix . 'https://op.example.com');
            $loaded = $cache->get('https://op.example.com');
            $loadedNow = $cache->get('https://op.example.com', $this->now + 29);

            return [$missing, $ttl, $loaded, $loadedNow];
        });

        self::assertNull($result[0]);
        self::assertIsInt($result[1]);
        self::assertGreaterThan(0, $result[1]);
        self::assertLessThanOrEqual(30, $result[1]);
        self::assertInstanceOf(ProviderMetadata::class, $result[2]);
        self::assertSame('https://op.example.com', $result[2]->issuer);
        self::assertSame(['openid', 'custom'], $result[2]->scopesSupported);
        self::assertEquals($result[2], $result[3]);
    }

    #[Test]
    public function expiresByExplicitClockAndDefaultTtl(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'discovery:';
        $cache = new RedisDiscoveryCache($client, $prefix, $this->clock(), 60);
        $metadata = $this->providerMetadata();

        $result = $this->runInCoroutine(function () use ($cache, $client, $prefix, $metadata): array {
            $cache->set('https://op.example.com', $metadata, $this->now + 30);
            $this->now += 30;
            $expired = $cache->get('https://op.example.com');
            $expiredExists = $client->exists($prefix . 'https://op.example.com');

            $cache->set('https://op.example.com', $metadata);
            $ttl = $client->ttl($prefix . 'https://op.example.com');
            $this->now += 59;
            $still = $cache->get('https://op.example.com');
            $this->now += 1;
            $afterTtl = $cache->get('https://op.example.com');

            return [$expired, $expiredExists, $ttl, $still, $afterTtl];
        });

        self::assertNull($result[0]);
        self::assertSame(0, $result[1]);
        self::assertIsInt($result[2]);
        self::assertGreaterThan(0, $result[2]);
        self::assertLessThanOrEqual(60, $result[2]);
        self::assertInstanceOf(ProviderMetadata::class, $result[3]);
        self::assertNull($result[4]);
    }

    #[Test]
    public function deleteClearRespectPrefixAndRemoveCorruptedPayload(): void
    {
        $client = $this->createClient();
        $primaryPrefix = $this->redisPrefix . 'discovery:';
        $otherPrefix = $this->redisPrefix . 'discovery-other:';
        $cache = new RedisDiscoveryCache($client, $primaryPrefix, $this->clock());
        $other = new RedisDiscoveryCache($client, $otherPrefix, $this->clock());
        $metadataA = $this->providerMetadata(['issuer' => 'https://a.example.com']);
        $metadataB = $this->providerMetadata(['issuer' => 'https://b.example.com']);
        $metadataOther = $this->providerMetadata(['issuer' => 'https://other.example.com']);

        $result = $this->runInCoroutine(function () use ($cache, $other, $client, $primaryPrefix, $metadataA, $metadataB, $metadataOther): array {
            $cache->set('https://a.example.com', $metadataA);
            $cache->set('https://b.example.com', $metadataB);
            $other->set('https://other.example.com', $metadataOther);

            $cache->delete('https://a.example.com');
            $afterDelete = $cache->get('https://a.example.com');
            $bStill = $cache->get('https://b.example.com');

            $client->set($primaryPrefix . 'https://corrupt.example.com', 'garbage');
            $corrupt = $cache->get('https://corrupt.example.com');
            $corruptExists = $client->exists($primaryPrefix . 'https://corrupt.example.com');

            $cache->clear();
            $bAfterClear = $cache->get('https://b.example.com');
            $otherAfterClear = $other->get('https://other.example.com');

            return [$afterDelete, $bStill, $corrupt, $corruptExists, $bAfterClear, $otherAfterClear];
        });

        self::assertNull($result[0]);
        self::assertInstanceOf(ProviderMetadata::class, $result[1]);
        self::assertNull($result[2]);
        self::assertSame(0, $result[3]);
        self::assertNull($result[4]);
        self::assertInstanceOf(ProviderMetadata::class, $result[5]);
    }

    #[Test]
    public function pastExpiryRemovesExistingEntryAndOperationsWithExplicitNowUseIt(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'discovery:';
        $cache = new RedisDiscoveryCache($client, $prefix, $this->clock(), 60);
        $metadata = $this->providerMetadata();

        $result = $this->runInCoroutine(function () use ($cache, $client, $prefix, $metadata): array {
            $cache->set('https://op.example.com', $metadata);
            $cache->set('https://op.example.com', $metadata, $this->now);
            $exists = $client->exists($prefix . 'https://op.example.com');
            $cache->set('https://op.example.com', $metadata, $this->now + 10);

            return [$exists, $cache->get('https://op.example.com', $this->now + 9), $cache->get('https://op.example.com', $this->now + 10)];
        });

        self::assertSame(0, $result[0]);
        self::assertInstanceOf(ProviderMetadata::class, $result[1]);
        self::assertNull($result[2]);
    }

    #[Test]
    public function reusesValidatedMetadataObjectForSamePolicy(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'discovery:';
        $cache = new RedisDiscoveryCache($client, $prefix, $this->clock(), 60);
        $metadata = $this->providerMetadata();

        $result = $this->runInCoroutine(function () use ($cache, $metadata): array {
            $cache->set('https://op.example.com', $metadata);
            $first = $cache->get('https://op.example.com', $this->now + 1);
            $second = $cache->get('https://op.example.com', $this->now + 1);
            $otherPolicy = $cache->getForPolicy('https://op.example.com', [], true, $this->now + 1);

            return [$first, $second, $otherPolicy];
        });

        self::assertInstanceOf(ProviderMetadata::class, $result[0]);
        self::assertSame($result[0], $result[1]);
        self::assertNotSame($result[0], $result[2]);
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $client = $this->createClient();

        try {
            new RedisDiscoveryCache($client, ' ');
            self::fail('Expected invalid prefix');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new RedisDiscoveryCache($client, $this->redisPrefix . 'discovery:', null, 0);
    }

    #[Test]
    public function cachedEntryInvalidatesWhenRawChangesExpiresOrIsDeleted(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'discovery:';
        $cache = new RedisDiscoveryCache($client, $prefix, $this->clock(), 60);
        $issuer = 'https://op.example.com';
        $metadata = $this->providerMetadata(['issuer' => $issuer, 'scopes_supported' => ['openid']]);
        $changedMetadata = $this->providerMetadata(['issuer' => $issuer, 'scopes_supported' => ['openid', 'changed']]);

        $result = $this->runInCoroutine(function () use ($cache, $client, $prefix, $issuer, $metadata, $changedMetadata): array {
            $cache->set($issuer, $metadata, $this->now + 30);
            $first = $cache->get($issuer, $this->now + 1);
            $changedRaw = json_encode([
                'issuer' => $changedMetadata->issuer,
                'metadata' => $changedMetadata->toArray(),
                'expires_at' => $this->now + 30,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $client->set($prefix . $issuer, $changedRaw);
            $second = $cache->get($issuer, $this->now + 2);
            $expired = $cache->get($issuer, $this->now + 30);
            $existsAfterExpiry = $client->exists($prefix . $issuer);

            $cache->set($issuer, $metadata, $this->now + 60);
            $warm = $cache->get($issuer, $this->now + 3);
            $cache->delete($issuer);
            $afterDelete = $cache->get($issuer, $this->now + 3);
            $existsAfterDelete = $client->exists($prefix . $issuer);

            return [$first, $second, $expired, $existsAfterExpiry, $warm, $afterDelete, $existsAfterDelete];
        });

        self::assertSame(['openid'], $result[0]?->scopesSupported);
        self::assertSame(['openid', 'changed'], $result[1]?->scopesSupported);
        self::assertNull($result[2]);
        self::assertSame(0, $result[3]);
        self::assertInstanceOf(ProviderMetadata::class, $result[4]);
        self::assertNull($result[5]);
        self::assertSame(0, $result[6]);
    }

    #[Test]
    public function rejectsEntryStoredUnderAnotherIssuerKey(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'discovery:';
        $cache = new RedisDiscoveryCache($client, $prefix, $this->clock(), 60);
        $metadata = $this->providerMetadata();

        $result = $this->runInCoroutine(function () use ($cache, $client, $prefix, $metadata): array {
            $cache->set('https://other.example.com', $metadata);
            $loaded = $cache->get('https://other.example.com');
            $exists = $client->exists($prefix . 'https://other.example.com');

            return [$loaded, $exists];
        });

        self::assertNull($result[0]);
        self::assertSame(0, $result[1]);
    }

    #[Test]
    public function defaultGetRejectsPoisonedExpandedPolicyEntry(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'discovery:';
        $cache = new RedisDiscoveryCache($client, $prefix, $this->clock(), 60);
        $issuer = 'https://op.example.com';
        $metadata = $this->providerMetadata()->toArray();
        $metadata['token_endpoint'] = 'https://api.example.com/token';

        $result = $this->runInCoroutine(function () use ($cache, $client, $prefix, $issuer, $metadata): array {
            $poisoned = json_encode([
                'issuer' => $issuer,
                'metadata' => $metadata,
                'allowed_endpoint_hosts' => ['api.example.com'],
                'allow_insecure_http' => false,
                'expires_at' => $this->now + 60,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $client->setex($prefix . $issuer, 60, $poisoned);

            $defaultGet = $cache->get($issuer, $this->now + 1);
            $existsAfterDefault = $client->exists($prefix . $issuer);

            $client->setex($prefix . $issuer, 60, $poisoned);
            $policyGet = $cache->getForPolicy($issuer, ['api.example.com'], false, $this->now + 2);

            return [$defaultGet, $existsAfterDefault, $policyGet];
        });

        self::assertNull($result[0]);
        self::assertSame(0, $result[1]);
        self::assertInstanceOf(ProviderMetadata::class, $result[2]);
        self::assertSame('https://api.example.com/token', $result[2]->tokenEndpoint);
    }
}
