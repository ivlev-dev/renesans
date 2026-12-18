<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\OAuth2\Server\Dpop\RedisDpopReplayStore;
use Renesans\OAuth2\Server\Model\DeviceAuthorization;
use Renesans\OAuth2\Server\Model\PushedAuthorizationRequest;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\Redis\RedisDeviceCodeStore;
use Renesans\OAuth2\Server\Store\Redis\RedisPushedAuthorizationRequestStore;
use Renesans\Redis\Tests\RedisTestCase;

final class RedisAdvancedStoreTest extends RedisTestCase
{
    private function prefix(string $suffix = ''): string
    {
        return $this->keyPrefix . 'oauth2adv:' . $suffix;
    }

    #[Test]
    public function deviceCodeStorePersistsUpdatesConsumesAndPurges(): void
    {
        $redis = $this->createClient();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new RedisDeviceCodeStore($redis, $this->prefix(), $clock);
        $authorization = new DeviceAuthorization(
            deviceCodeHash: TokenGenerator::hash('device-raw'),
            userCode: 'ABCD-EFGH',
            clientId: 'web-app',
            scopes: ScopeSet::fromString('openid read'),
            expiresAt: 1600,
            createdAt: 1000,
            interval: 5,
        );

        $result = $this->runInCoroutine(function () use ($store, $authorization, &$now): array {
            $store->save($authorization);
            $byHash = $store->findByDeviceCodeHash($authorization->deviceCodeHash);
            $byUser = $store->findByUserCode('ABCD-EFGH');
            $count = $store->count();

            $authorization->recordPoll(1000);
            $authorization->approve('user-1');
            $store->save($authorization);
            $approved = $store->findByDeviceCodeHash($authorization->deviceCodeHash);
            $consumed = $store->consumeByDeviceCodeHash($authorization->deviceCodeHash);
            $afterConsume = $store->findByDeviceCodeHash($authorization->deviceCodeHash);
            $afterUser = $store->findByUserCode('ABCD-EFGH');

            $second = new DeviceAuthorization(
                deviceCodeHash: TokenGenerator::hash('device-raw-2'),
                userCode: 'WXYZ-2345',
                clientId: 'web-app',
                scopes: ScopeSet::fromString('read'),
                expiresAt: 1200,
                createdAt: 1000,
            );
            $store->save($second);
            $now = 1201;
            $store->purge();
            $expired = $store->findByDeviceCodeHash($second->deviceCodeHash);
            $finalCount = $store->count();

            return [
                'byHash' => $byHash,
                'byUser' => $byUser,
                'count' => $count,
                'approved' => $approved,
                'consumed' => $consumed,
                'afterConsume' => $afterConsume,
                'afterUser' => $afterUser,
                'expired' => $expired,
                'finalCount' => $finalCount,
            ];
        });

        self::assertInstanceOf(DeviceAuthorization::class, $result['byHash']);
        self::assertSame('ABCD-EFGH', $result['byHash']->userCode);
        self::assertSame('openid read', $result['byHash']->scopes->toString());
        self::assertInstanceOf(DeviceAuthorization::class, $result['byUser']);
        self::assertSame(1, $result['count']);
        self::assertInstanceOf(DeviceAuthorization::class, $result['approved']);
        self::assertSame(DeviceAuthorization::STATUS_APPROVED, $result['approved']->status());
        self::assertSame('user-1', $result['approved']->userId());
        self::assertSame(1000, $result['approved']->lastPolledAt());
        self::assertInstanceOf(DeviceAuthorization::class, $result['consumed']);
        self::assertNull($result['afterConsume']);
        self::assertNull($result['afterUser']);
        self::assertNull($result['expired']);
        self::assertSame(0, $result['finalCount']);
    }

    #[Test]
    public function pushedAuthorizationStoreConsumesOnceAndPurgesExpired(): void
    {
        $redis = $this->createClient();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new RedisPushedAuthorizationRequestStore($redis, $this->prefix(), $clock);
        $request = new PushedAuthorizationRequest(
            requestUri: 'urn:ietf:params:oauth:request_uri:abc123',
            clientId: 'web-app',
            parameters: [
                'response_type' => 'code',
                'client_id' => 'web-app',
                'redirect_uri' => 'https://client.example/callback',
                'scope' => 'openid',
                'state' => 'state-1',
            ],
            expiresAt: 1090,
            createdAt: 1000,
        );

        $result = $this->runInCoroutine(function () use ($store, $request, &$now): array {
            $store->save($request);
            $found = $store->find($request->requestUri);
            $consumed = $store->consume($request->requestUri);
            $replay = $store->consume($request->requestUri);
            $countAfter = $store->count();

            $second = new PushedAuthorizationRequest(
                requestUri: 'urn:ietf:params:oauth:request_uri:expired',
                clientId: 'web-app',
                parameters: ['response_type' => 'code'],
                expiresAt: 1010,
                createdAt: 1000,
            );
            $store->save($second);
            $now = 1011;
            $expired = $store->find($second->requestUri);
            $store->purge();

            return [
                'found' => $found,
                'consumed' => $consumed,
                'replay' => $replay,
                'countAfter' => $countAfter,
                'expired' => $expired,
                'count' => $store->count(),
            ];
        });

        self::assertInstanceOf(PushedAuthorizationRequest::class, $result['found']);
        self::assertSame('state-1', $result['found']->parameters['state'] ?? null);
        self::assertInstanceOf(PushedAuthorizationRequest::class, $result['consumed']);
        self::assertSame('web-app', $result['consumed']->clientId);
        self::assertNull($result['replay']);
        self::assertSame(0, $result['countAfter']);
        self::assertNull($result['expired']);
        self::assertSame(0, $result['count']);
    }

    #[Test]
    public function dpopReplayStoreRejectsDuplicateJti(): void
    {
        $redis = $this->createClient();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new RedisDpopReplayStore($redis, $this->prefix(), $clock);

        $result = $this->runInCoroutine(function () use ($store): array {
            $first = $store->consume('jti-1', 1060);
            $second = $store->consume('jti-1', 1060);
            $other = $store->consume('jti-2', 1060);
            $count = $store->count();

            return [$first, $second, $other, $count];
        });

        self::assertTrue($result[0]);
        self::assertFalse($result[1]);
        self::assertTrue($result[2]);
        self::assertSame(2, $result[3]);
    }

    #[Test]
    public function deviceCodeStoreReindexesUserCodeAndDropsCorruptPayloads(): void
    {
        $redis = $this->createClient();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $prefix = $this->prefix('reindex:');
        $store = new RedisDeviceCodeStore($redis, $prefix, $clock);
        $hash = TokenGenerator::hash('reindex-device');
        $first = new DeviceAuthorization(
            deviceCodeHash: $hash,
            userCode: 'ABCD-EFGH',
            clientId: 'web-app',
            scopes: ScopeSet::fromString('openid'),
            expiresAt: 1600,
            createdAt: 1000,
        );
        $renamed = new DeviceAuthorization(
            deviceCodeHash: $hash,
            userCode: 'WXYZ-2345',
            clientId: 'web-app',
            scopes: ScopeSet::fromString('openid'),
            expiresAt: 1600,
            createdAt: 1000,
        );
        $corruptHash = 'corrupt-device-hash';

        $result = $this->runInCoroutine(function () use ($store, $redis, $prefix, $first, $renamed, $hash, $corruptHash): array {
            $store->save($first);
            $store->save($renamed);
            $old = $store->findByUserCode('ABCD-EFGH');
            $new = $store->findByUserCode('WXYZ-2345');
            $consumed = $store->consumeByDeviceCodeHash($hash);
            $after = $store->findByDeviceCodeHash($hash);
            $afterUser = $store->findByUserCode('WXYZ-2345');

            $redis->setex($prefix . 'device:' . $corruptHash, 60, '{bad');
            $corrupt = $store->findByDeviceCodeHash($corruptHash);
            $corruptExists = $redis->exists($prefix . 'device:' . $corruptHash);
            $missing = $store->consumeByDeviceCodeHash('missing-device-hash');

            return [$old, $new, $consumed, $after, $afterUser, $corrupt, $corruptExists, $missing];
        });

        self::assertNull($result[0]);
        self::assertInstanceOf(DeviceAuthorization::class, $result[1]);
        self::assertSame('WXYZ-2345', $result[1]->userCode);
        self::assertInstanceOf(DeviceAuthorization::class, $result[2]);
        self::assertSame('WXYZ-2345', $result[2]->userCode);
        self::assertNull($result[3]);
        self::assertNull($result[4]);
        self::assertNull($result[5]);
        self::assertSame(0, $result[6]);
        self::assertNull($result[7]);
    }
}
