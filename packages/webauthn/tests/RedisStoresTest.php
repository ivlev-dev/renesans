<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Redis\Tests\RedisTestCase;
use Renesans\WebAuthn\ChallengeData;
use Renesans\WebAuthn\ChallengeException;
use Renesans\WebAuthn\Credential;
use Renesans\WebAuthn\CredentialNotFoundException;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\RedisChallengeStore;
use Renesans\WebAuthn\RedisCredentialStore;
use Renesans\WebAuthn\WebAuthnException;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

final class RedisStoresTest extends RedisTestCase
{
    private string $challengePrefix = '';

    private string $credentialPrefix = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyPrefix = 'renesans:webauthn:test:' . bin2hex(random_bytes(6)) . ':';
        $this->challengePrefix = $this->keyPrefix . 'challenge:';
        $this->credentialPrefix = $this->keyPrefix . 'credential:';
    }

    #[Test]
    public function challengeStoreStoresConsumesOnceAndPreservesAllFields(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $client = $this->createClient();
        $store = new RedisChallengeStore($client, $this->challengePrefix, $clock);
        $challenge = Base64Url::encode("\x00\xffchallenge-bytes");
        $metadata = [
            'userName' => 'alice',
            'bytes' => "\x00\x01\xff\xfe",
            'nested' => ['list' => [1, -2, 3.5], 'flag' => true, 'empty' => null],
        ];
        $data = new ChallengeData(
            challenge: 'ignored',
            type: 'registration',
            rpId: 'example.com',
            userId: "\x00user\xff-bytes",
            allowCredentials: null,
            createdAt: 0,
            expiresAt: 0,
            metadata: $metadata,
        );

        $result = $this->runInCoroutine(function () use ($store, $challenge, $data): array {
            $store->store($challenge, $data, 60);
            $consumed = $store->consume($challenge);
            $second = $store->consume($challenge);
            $store->store('auth-challenge', new ChallengeData(
                challenge: 'auth-challenge',
                type: 'authentication',
                rpId: 'example.com',
                userId: null,
                allowCredentials: ['cred-1', 'cred-2'],
                createdAt: 0,
                expiresAt: 0,
            ), 10);
            $authConsumed = $store->consume('auth-challenge');

            return [
                'consumed' => $consumed,
                'second' => $second,
                'authConsumed' => $authConsumed,
            ];
        });

        $consumed = $result['consumed'];
        self::assertInstanceOf(ChallengeData::class, $consumed);
        self::assertSame($challenge, $consumed->challenge);
        self::assertSame('registration', $consumed->type);
        self::assertSame('example.com', $consumed->rpId);
        self::assertSame("\x00user\xff-bytes", $consumed->userId);
        self::assertNull($consumed->allowCredentials);
        self::assertSame(1000, $consumed->createdAt);
        self::assertSame(1060, $consumed->expiresAt);
        self::assertSame($metadata, $consumed->metadata);
        self::assertNull($result['second']);

        $authConsumed = $result['authConsumed'];
        self::assertInstanceOf(ChallengeData::class, $authConsumed);
        self::assertSame('authentication', $authConsumed->type);
        self::assertNull($authConsumed->userId);
        self::assertSame(['cred-1', 'cred-2'], $authConsumed->allowCredentials);
        self::assertSame(1000, $authConsumed->createdAt);
        self::assertSame(1010, $authConsumed->expiresAt);
    }

    #[Test]
    public function challengeStoreHandlesUnknownExpiredAndExplicitNow(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $client = $this->createClient();
        $store = new RedisChallengeStore($client, $this->challengePrefix, $clock);
        $data = static fn (string $challenge): ChallengeData => new ChallengeData(
            challenge: $challenge,
            type: 'authentication',
            rpId: 'example.com',
            userId: null,
            allowCredentials: null,
            createdAt: 0,
            expiresAt: 0,
        );

        $result = $this->runInCoroutine(function () use ($store, $data, &$now): array {
            $unknown = $store->consume('does-not-exist');
            $store->store('expired', $data('expired'), 10);
            $now = 1010;
            $expired = $store->consume('expired');
            $now = 1000;
            $store->store('explicit-before', $data('explicit-before'), 60);
            $before = $store->consume('explicit-before', 1059);
            $store->store('explicit-at', $data('explicit-at'), 60);
            $at = $store->consume('explicit-at', 1060);

            return [
                'unknown' => $unknown,
                'expired' => $expired,
                'before' => $before,
                'at' => $at,
            ];
        });

        self::assertNull($result['unknown']);
        self::assertNull($result['expired']);
        self::assertInstanceOf(ChallengeData::class, $result['before']);
        self::assertNull($result['at']);
    }

    #[Test]
    public function challengeStoreCleanupRemovesOnlyExpiredEntries(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $client = $this->createClient();
        $store = new RedisChallengeStore($client, $this->challengePrefix, $clock);
        $data = static fn (string $challenge): ChallengeData => new ChallengeData(
            challenge: $challenge,
            type: 'authentication',
            rpId: 'example.com',
            userId: null,
            allowCredentials: null,
            createdAt: 0,
            expiresAt: 0,
        );

        $result = $this->runInCoroutine(function () use ($store, $data, &$now): array {
            $store->store('c1', $data('c1'), 10);
            $store->store('c2', $data('c2'), 20);
            $store->store('c3', $data('c3'), 30);
            $now = 1010;
            $first = $store->cleanup();
            $now = 1020;
            $second = $store->cleanup();
            $last = $store->consume('c3', 1030);
            $third = $store->cleanup(1030);

            return [
                'first' => $first,
                'second' => $second,
                'last' => $last,
                'third' => $third,
            ];
        });

        self::assertSame(1, $result['first']);
        self::assertSame(1, $result['second']);
        self::assertNull($result['last']);
        self::assertSame(0, $result['third']);
    }

    #[Test]
    public function challengeStoreValidatesInputAndDoesNotLogChallenge(): void
    {
        $client = $this->createClient();
        $store = new RedisChallengeStore($client, $this->challengePrefix, static fn (): int => 1000);
        $data = new ChallengeData('authentication', null, null, 'example.com', 0, 0, challenge: 'ch');
        $challenge = Base64Url::encode('secret-challenge-value');

        $result = $this->runInCoroutine(function () use ($store, $data, $challenge, $client): array {
            $emptyChallenge = false;

            try {
                $store->store('', $data, 60);
            } catch (ChallengeException) {
                $emptyChallenge = true;
            }

            $zeroTtl = false;

            try {
                $store->store('ch', $data, 0);
            } catch (ChallengeException) {
                $zeroTtl = true;
            }

            $negativeTtl = false;

            try {
                $store->store('ch', $data, -5);
            } catch (ChallengeException) {
                $negativeTtl = true;
            }

            $store->store($challenge, new ChallengeData(
                challenge: $challenge,
                type: 'registration',
                rpId: 'example.com',
                userId: 'user-1',
                allowCredentials: null,
                createdAt: 1000,
                expiresAt: 1060,
            ), 60);

            $keys = $client->command('KEYS', $this->challengePrefix . '*');

            return [
                'emptyChallenge' => $emptyChallenge,
                'zeroTtl' => $zeroTtl,
                'negativeTtl' => $negativeTtl,
                'keys' => $keys,
            ];
        });

        self::assertTrue($result['emptyChallenge']);
        self::assertTrue($result['zeroTtl']);
        self::assertTrue($result['negativeTtl']);
        self::assertIsArray($result['keys']);
        self::assertCount(1, $result['keys']);

        foreach ($result['keys'] as $key) {
            self::assertIsString($key);
            self::assertStringNotContainsString($challenge, $key);
        }
    }

    #[Test]
    public function challengeStorePrefixesAreIsolated(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $client = $this->createClient();
        $first = new RedisChallengeStore($client, $this->challengePrefix . 'a:', $clock);
        $second = new RedisChallengeStore($client, $this->challengePrefix . 'b:', $clock);
        $data = new ChallengeData(
            challenge: 'shared',
            type: 'authentication',
            rpId: 'example.com',
            userId: null,
            allowCredentials: null,
            createdAt: 0,
            expiresAt: 0,
        );

        $result = $this->runInCoroutine(function () use ($first, $second, $data): array {
            $first->store('shared', $data, 10);
            $secondMissing = $second->consume('shared');
            $first->store('temp', $data, 10);
            $firstRemoved = $first->cleanup(2000);
            $second->store('temp', $data, 10);
            $secondRemoved = $second->cleanup(2000);

            return [
                'secondMissing' => $secondMissing,
                'firstRemoved' => $firstRemoved,
                'secondRemoved' => $secondRemoved,
            ];
        });

        self::assertNull($result['secondMissing']);
        self::assertSame(2, $result['firstRemoved']);
        self::assertSame(1, $result['secondRemoved']);
    }

    #[Test]
    public function credentialStoreSupportsCrudAndRoundTripsAllFields(): void
    {
        $now = 2000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $client = $this->createClient();
        $store = new RedisCredentialStore($client, $this->credentialPrefix, $clock);
        $credential = $this->credential(
            id: 'cred-1',
            userId: "\x00user\xff-bytes",
            userName: 'alice',
            displayName: "\xD0\x90\xD0\xBB\xD0\xB8\xD1\x81\xD0\xB0",
            signCount: 3,
        );
        $missingId = Base64Url::encode('cred-missing');

        $result = $this->runInCoroutine(function () use ($store, $credential, $missingId, &$now): array {
            $missingCredential = $store->findByCredentialId($missingId);
            $missingUser = $store->findByUserId('missing-user');
            $store->save($credential);
            $found = $store->findByCredentialId($credential->credentialId);
            $byUser = $store->findByUserId($credential->userId);
            $now = 2500;
            $store->updateSignCount($credential->credentialId, 9);
            $updated = $store->findByCredentialId($credential->credentialId);
            $store->delete($credential->credentialId);
            $afterDelete = $store->findByCredentialId($credential->credentialId);
            $userAfterDelete = $store->findByUserId($credential->userId);

            return [
                'missingCredential' => $missingCredential,
                'missingUser' => $missingUser,
                'found' => $found,
                'byUser' => $byUser,
                'updated' => $updated,
                'afterDelete' => $afterDelete,
                'userAfterDelete' => $userAfterDelete,
            ];
        });

        self::assertNull($result['missingCredential']);
        self::assertSame([], $result['missingUser']);
        self::assertEquals($credential, $result['found']);
        self::assertEquals([$credential], $result['byUser']);
        self::assertEquals($credential->withSignCount(9, 2500), $result['updated']);
        self::assertNull($result['afterDelete']);
        self::assertSame([], $result['userAfterDelete']);
    }

    #[Test]
    public function credentialStoreValidatesSignCountUpdatesAndDeleteOnMissing(): void
    {
        $now = 2000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $client = $this->createClient();
        $store = new RedisCredentialStore($client, $this->credentialPrefix, $clock);
        $credential = $this->credential('cred-1', 'user-1');

        $result = $this->runInCoroutine(function () use ($store, $credential): array {
            $store->save($credential);
            $negativeRejected = false;

            try {
                $store->updateSignCount($credential->credentialId, -1);
            } catch (InvalidArgumentException) {
                $negativeRejected = true;
            }

            $afterNegative = $store->findByCredentialId($credential->credentialId);
            $store->delete($credential->credentialId);
            $store->delete($credential->credentialId);
            $missingUpdate = false;

            try {
                $store->updateSignCount($credential->credentialId, 8);
            } catch (CredentialNotFoundException) {
                $missingUpdate = true;
            }

            return [
                'negativeRejected' => $negativeRejected,
                'afterNegative' => $afterNegative,
                'missingUpdate' => $missingUpdate,
            ];
        });

        self::assertTrue($result['negativeRejected']);
        self::assertEquals($credential, $result['afterNegative']);
        self::assertTrue($result['missingUpdate']);
    }

    #[Test]
    public function credentialStoreSupportsMultipleUsersOverwritesAndReindexing(): void
    {
        $client = $this->createClient();
        $store = new RedisCredentialStore($client, $this->credentialPrefix, static fn (): int => 2000);
        $first = $this->credential('cred-a', 'user-1', signCount: 1);
        $second = $this->credential('cred-b', 'user-1', signCount: 2);
        $third = $this->credential('cred-c', 'user-2', signCount: 3);

        $result = $this->runInCoroutine(function () use ($store, $first, $second, $third): array {
            $store->save($first);
            $store->save($second);
            $store->save($third);
            $user1 = $this->sortedIds($store->findByUserId('user-1'));
            $user2 = $this->sortedIds($store->findByUserId('user-2'));
            $overwrittenSameUser = $first->withSignCount(11, 2100);
            $store->save($overwrittenSameUser);
            $user1AfterOverwrite = $this->sortedIds($store->findByUserId('user-1'));
            $foundOverwritten = $store->findByCredentialId($first->credentialId);
            $moved = $this->credential('cred-a', 'user-2', signCount: 12);
            $store->save($moved);
            $user1AfterMove = $this->sortedIds($store->findByUserId('user-1'));
            $user2AfterMove = $this->sortedIds($store->findByUserId('user-2'));
            $store->delete($moved->credentialId);
            $user1AfterDelete = $this->sortedIds($store->findByUserId('user-1'));
            $user2AfterDelete = $this->sortedIds($store->findByUserId('user-2'));

            return [
                'user1' => $user1,
                'user2' => $user2,
                'user1AfterOverwrite' => $user1AfterOverwrite,
                'foundOverwritten' => $foundOverwritten,
                'user1AfterMove' => $user1AfterMove,
                'user2AfterMove' => $user2AfterMove,
                'user1AfterDelete' => $user1AfterDelete,
                'user2AfterDelete' => $user2AfterDelete,
            ];
        });

        self::assertSame([$first->credentialId, $second->credentialId], $result['user1']);
        self::assertSame([$third->credentialId], $result['user2']);
        self::assertSame([$first->credentialId, $second->credentialId], $result['user1AfterOverwrite']);
        self::assertInstanceOf(Credential::class, $result['foundOverwritten']);
        self::assertSame(11, $result['foundOverwritten']->signCount);
        self::assertSame([$second->credentialId], $result['user1AfterMove']);
        self::assertSame([$first->credentialId, $third->credentialId], $result['user2AfterMove']);
        self::assertSame([$second->credentialId], $result['user1AfterDelete']);
        self::assertSame([$third->credentialId], $result['user2AfterDelete']);
    }

    #[Test]
    public function credentialStorePrefixesAreIsolated(): void
    {
        $client = $this->createClient();
        $firstStore = new RedisCredentialStore($client, $this->credentialPrefix . 'a:', static fn (): int => 2000);
        $secondStore = new RedisCredentialStore($client, $this->credentialPrefix . 'b:', static fn (): int => 2000);
        $first = $this->credential('cred-shared', 'user-a', signCount: 1);
        $second = $this->credential('cred-shared', 'user-b', signCount: 2);

        $result = $this->runInCoroutine(function () use ($firstStore, $secondStore, $first, $second): array {
            $firstStore->save($first);
            $secondBeforeSave = $secondStore->findByCredentialId($first->credentialId);
            $secondStore->save($second);
            $firstFound = $firstStore->findByCredentialId($first->credentialId);
            $secondFound = $secondStore->findByCredentialId($first->credentialId);
            $firstUser = $firstStore->findByUserId('user-a');
            $secondUserA = $secondStore->findByUserId('user-a');
            $secondUserB = $secondStore->findByUserId('user-b');
            $secondStore->delete($second->credentialId);
            $firstAfterSecondDelete = $firstStore->findByCredentialId($first->credentialId);

            return [
                'secondBeforeSave' => $secondBeforeSave,
                'firstFound' => $firstFound,
                'secondFound' => $secondFound,
                'firstUser' => $firstUser,
                'secondUserA' => $secondUserA,
                'secondUserB' => $secondUserB,
                'firstAfterSecondDelete' => $firstAfterSecondDelete,
            ];
        });

        self::assertNull($result['secondBeforeSave']);
        self::assertEquals($first, $result['firstFound']);
        self::assertEquals($second, $result['secondFound']);
        self::assertEquals([$first], $result['firstUser']);
        self::assertSame([], $result['secondUserA']);
        self::assertEquals([$second], $result['secondUserB']);
        self::assertEquals($first, $result['firstAfterSecondDelete']);
    }

    #[Test]
    public function challengeStoreAppliesRedisTtlAndHandlesCorruptedEntries(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $client = $this->createClient();
        $store = new RedisChallengeStore($client, $this->challengePrefix, $clock);
        $data = new ChallengeData(
            challenge: 'ignored',
            type: 'authentication',
            rpId: 'example.com',
            userId: null,
            allowCredentials: null,
            createdAt: 0,
            expiresAt: 0,
        );

        $result = $this->runInCoroutine(function () use ($store, $client, $data, $now): array {
            $store->store('ttl-challenge', $data, 30);
            $ttl = $client->ttl($this->challengePrefix . hash('sha256', 'ttl-challenge'));
            $corruptKey = $this->challengePrefix . hash('sha256', 'corrupt');
            $client->set($corruptKey, '{broken-json', 60);
            $corruptRejected = false;

            try {
                $store->consume('corrupt');
            } catch (ChallengeException) {
                $corruptRejected = true;
            }

            $client->set($corruptKey, '{broken-json', 60);
            $removed = $store->cleanup($now);
            $corruptAfterCleanup = $client->get($corruptKey);
            $live = $store->consume('ttl-challenge', $now);

            return [
                'ttl' => $ttl,
                'corruptRejected' => $corruptRejected,
                'removed' => $removed,
                'corruptAfterCleanup' => $corruptAfterCleanup,
                'live' => $live,
                'secondLive' => $store->consume('ttl-challenge', $now),
            ];
        });

        self::assertGreaterThan(0, $result['ttl']);
        self::assertLessThanOrEqual(30, $result['ttl']);
        self::assertTrue($result['corruptRejected']);
        self::assertSame(1, $result['removed']);
        self::assertNull($result['corruptAfterCleanup']);
        self::assertInstanceOf(ChallengeData::class, $result['live']);
        self::assertSame(1000, $result['live']->createdAt);
        self::assertSame(1030, $result['live']->expiresAt);
        self::assertNull($result['secondLive']);
    }

    #[Test]
    public function challengeStoreConsumeIsAtomicAcrossConcurrentCoroutines(): void
    {
        $client = $this->createClient();
        $store = new RedisChallengeStore($client, $this->challengePrefix, static fn (): int => 1000);
        $data = new ChallengeData(
            challenge: 'race-challenge',
            type: 'registration',
            rpId: 'example.com',
            userId: 'user-race',
            allowCredentials: null,
            createdAt: 0,
            expiresAt: 1060,
        );

        $result = $this->runInCoroutine(function () use ($store, $data): array {
            $store->store('race-challenge', $data, 60);
            $futures = [];

            for ($index = 0; $index < 16; $index++) {
                $futures[] = async(static fn (): ?ChallengeData => $store->consume('race-challenge'));
            }

            $consumed = [];

            foreach ($futures as $future) {
                $value = await($future);

                if ($value !== null) {
                    $consumed[] = $value;
                }
            }

            return [
                'consumed' => $consumed,
                'second' => $store->consume('race-challenge'),
            ];
        });

        self::assertCount(1, $result['consumed']);
        self::assertSame('race-challenge', $result['consumed'][0]->challenge);
        self::assertNull($result['second']);
    }

    #[Test]
    public function credentialStoreHandlesCorruptedPayloadsAndDanglingIndexMembers(): void
    {
        $client = $this->createClient();
        $store = new RedisCredentialStore($client, $this->credentialPrefix, static fn (): int => 2000);
        $credential = $this->credential('cred-corrupt', 'user-corrupt');

        $result = $this->runInCoroutine(function () use ($store, $client, $credential): array {
            $store->save($credential);
            $credentialKey = $this->credentialPrefix . 'id:' . $credential->credentialId;
            $userKey = $this->credentialPrefix . 'user:' . hash('sha256', $credential->userId);
            $client->set($credentialKey, '{"broken":');
            $findFailed = false;

            try {
                $store->findByCredentialId($credential->credentialId);
            } catch (WebAuthnException) {
                $findFailed = true;
            }

            $updateFailed = false;

            try {
                $store->updateSignCount($credential->credentialId, 5);
            } catch (WebAuthnException) {
                $updateFailed = true;
            }

            $listFailed = false;

            try {
                $store->findByUserId($credential->userId);
            } catch (WebAuthnException) {
                $listFailed = true;
            }

            $store->delete($credential->credentialId);
            $client->sadd($userKey, 'missing-credential-id');
            $store->delete('missing-credential-id');

            return [
                'findFailed' => $findFailed,
                'updateFailed' => $updateFailed,
                'listFailed' => $listFailed,
                'afterDelete' => $store->findByCredentialId($credential->credentialId),
                'userAfterDelete' => $store->findByUserId($credential->userId),
            ];
        });

        self::assertTrue($result['findFailed']);
        self::assertTrue($result['updateFailed']);
        self::assertTrue($result['listFailed']);
        self::assertNull($result['afterDelete']);
        self::assertSame([], $result['userAfterDelete']);
    }

    #[Test]
    public function credentialStoreBatchLoadsManyCredentialsForUser(): void
    {
        $client = $this->createClient();
        $store = new RedisCredentialStore($client, $this->credentialPrefix, static fn (): int => 2000);
        $expected = [];

        for ($index = 0; $index < 12; $index++) {
            $expected[] = $this->credential('batch-cred-' . $index, 'user-batch', signCount: $index);
        }

        $result = $this->runInCoroutine(function () use ($store, $expected): array {
            foreach ($expected as $credential) {
                $store->save($credential);
            }

            return $store->findByUserId('user-batch');
        });

        $ids = $this->sortedIds($result);
        $expectedIds = $this->sortedIds($expected);
        self::assertSame($expectedIds, $ids);
        self::assertCount(12, $result);
    }

    private function credential(string $id, string $userId, string $userName = 'alice', string $displayName = 'Alice', int $signCount = 3): Credential
    {
        return new Credential(
            credentialId: Base64Url::encode($id),
            userId: $userId,
            publicKeyCose: Base64Url::encode("\x00cose\xff-key"),
            userName: $userName,
            displayName: $displayName,
            signCount: $signCount,
            aaguid: '00112233445566778899aabbccddeeff',
            transports: ['internal', 'hybrid'],
            createdAt: 1000,
            updatedAt: 1100,
            backupEligible: true,
            backupState: false,
        );
    }

    /**
     * @param list<Credential> $credentials
     * @return list<string>
     */
    private function sortedIds(array $credentials): array
    {
        $ids = [];

        foreach ($credentials as $credential) {
            $ids[] = $credential->credentialId;
        }

        sort($ids);

        return $ids;
    }

}
