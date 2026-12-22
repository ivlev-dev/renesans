<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebAuthn\ChallengeData;
use Renesans\WebAuthn\ChallengeException;
use Renesans\WebAuthn\Credential;
use Renesans\WebAuthn\CredentialNotFoundException;
use Renesans\WebAuthn\InMemoryChallengeStore;
use Renesans\WebAuthn\InMemoryCredentialStore;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\RegisteredCredential;

final class StoresTest extends TestCase
{
    #[Test]
    public function challengeStoreStoresConsumesOnceAndPreservesData(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemoryChallengeStore($clock);
        $data = new ChallengeData(
            challenge: 'ch-1',
            type: 'registration',
            rpId: 'example.com',
            userId: 'user-1',
            allowCredentials: null,
            createdAt: 0,
            expiresAt: 0,
            metadata: ['userName' => 'alice'],
        );

        $store->store('ch-1', $data, 60);
        self::assertSame(1, $store->count());

        $stored = $store->consume('ch-1');

        self::assertNotNull($stored);
        self::assertSame('ch-1', $stored->challenge);
        self::assertSame('registration', $stored->type);
        self::assertSame('example.com', $stored->rpId);
        self::assertSame('user-1', $stored->userId);
        self::assertNull($stored->allowCredentials);
        self::assertSame(1000, $stored->createdAt);
        self::assertSame(1060, $stored->expiresAt);
        self::assertSame(['userName' => 'alice'], $stored->metadata);
        self::assertNull($store->consume('ch-1'));
        self::assertSame(0, $store->count());

        $store->store('ch-2', new ChallengeData(
            type: 'authentication',
            userId: null,
            allowCredentials: ['cred-1', 'cred-2'],
            rpId: 'example.com',
            createdAt: 0,
            expiresAt: 0,
            challenge: 'ch-2',
        ), 10);
        $second = $store->consume('ch-2');

        self::assertNotNull($second);
        self::assertSame(['cred-1', 'cred-2'], $second->allowCredentials);
        self::assertNull($second->userId);
    }

    #[Test]
    public function challengeStoreHonorsTtlExpirationAndCleanup(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemoryChallengeStore($clock);
        $data = static fn (string $challenge): ChallengeData => new ChallengeData(
            type: 'authentication',
            userId: null,
            allowCredentials: null,
            rpId: 'example.com',
            createdAt: 0,
            expiresAt: 0,
            challenge: $challenge,
        );

        $store->store('expired', $data('expired'), 10);
        $now = 1010;
        self::assertNull($store->consume('expired'));
        self::assertSame(0, $store->count());

        $now = 1000;
        $store->store('explicit-before', $data('explicit-before'), 60);
        self::assertNotNull($store->consume('explicit-before', 1059));
        $store->store('explicit-at', $data('explicit-at'), 60);
        self::assertNull($store->consume('explicit-at', 1060));

        $store->store('c1', $data('c1'), 10);
        $store->store('c2', $data('c2'), 20);
        $store->store('c3', $data('c3'), 30);
        $now = 1010;
        self::assertSame(1, $store->cleanup());
        self::assertSame(2, $store->count());
        $now = 1020;
        self::assertSame(1, $store->cleanup());
        self::assertSame(1, $store->count());
        self::assertNull($store->consume('c3', 1030));
        self::assertSame(0, $store->cleanup(1030));
    }

    #[Test]
    public function challengeStoreValidatesInput(): void
    {
        $store = new InMemoryChallengeStore(static fn (): int => 1000);
        $data = new ChallengeData('authentication', null, null, 'example.com', 0, 0, challenge: 'ch');

        try {
            $store->store('', $data, 60);
            self::fail('Empty challenge key was accepted.');
        } catch (ChallengeException) {
            self::addToAssertionCount(1);
        }

        try {
            $store->store('ch', $data, 0);
            self::fail('Zero TTL was accepted.');
        } catch (ChallengeException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(ChallengeException::class);
        $store->store('ch', $data, -5);
    }

    #[Test]
    public function challengeDataValidationRejectsInvalidValues(): void
    {
        foreach ([
            fn () => new ChallengeData('', null, null, 'example.com', 0, 0),
            fn () => new ChallengeData('other', null, null, 'example.com', 1040, 1000),
            fn () => new ChallengeData('registration', null, null, '', 0, 0),
            fn () => new ChallengeData('registration', null, null, 'example.com', -1, 0),
            fn () => new ChallengeData('registration', null, null, 'example.com', 10, 9),
            fn () => new ChallengeData('registration', null, [''], 'example.com', 0, 0),
            fn () => new ChallengeData('registration', null, [123], 'example.com', 0, 0),
        ] as $call) {
            try {
                $call();
                self::fail('Invalid challenge data was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function credentialStoreSupportsCrudAndSignCountUpdates(): void
    {
        $now = 2000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemoryCredentialStore($clock);
        $credentialId = Base64Url::encode('cred-1');
        $credential = new Credential(
            credentialId: $credentialId,
            userId: 'user-1',
            publicKeyCose: Base64Url::encode('cose-key'),
            userName: 'alice',
            displayName: 'Alice',
            signCount: 3,
            aaguid: '00112233445566778899aabbccddeeff',
            transports: ['internal', 'hybrid'],
            createdAt: 1000,
            updatedAt: 1000,
            backupEligible: true,
            backupState: false,
        );

        $store->save($credential);
        self::assertSame($credential, $store->findByCredentialId($credentialId));
        self::assertSame([$credential], $store->findByUserId('user-1'));
        self::assertSame([], $store->findByUserId('user-2'));
        self::assertNull($store->findByCredentialId(Base64Url::encode('cred-other')));

        $store->updateSignCount($credentialId, 7);
        $updated = $store->findByCredentialId($credentialId);

        self::assertNotNull($updated);
        self::assertSame(7, $updated->signCount);
        self::assertSame(1000, $updated->createdAt);
        self::assertSame(2000, $updated->updatedAt);
        self::assertTrue($updated->backupEligible);
        self::assertFalse($updated->backupState);
        self::assertSame(['internal', 'hybrid'], $updated->transports);

        try {
            $store->updateSignCount($credentialId, -1);
            self::fail('Negative sign count was accepted.');
        } catch (InvalidArgumentException) {
            self::assertSame(7, $store->findByCredentialId($credentialId)?->signCount);
        }

        $store->delete($credentialId);
        self::assertNull($store->findByCredentialId($credentialId));
        self::assertSame([], $store->findByUserId('user-1'));

        $this->expectException(CredentialNotFoundException::class);
        $store->updateSignCount($credentialId, 8);
    }

    #[Test]
    public function credentialStoreReindexesOwnershipOnSaveAndDelete(): void
    {
        $store = new InMemoryCredentialStore(static fn (): int => 2000);
        $key = Base64Url::encode('cose-key');
        $credentialId = Base64Url::encode('cred-move');
        $otherId = Base64Url::encode('cred-other');
        $first = new Credential($credentialId, 'user-1', $key);
        $other = new Credential($otherId, 'user-1', $key);
        $moved = new Credential($credentialId, 'user-2', $key);

        $store->save($first);
        $store->save($other);
        $store->save($moved);

        self::assertSame([$other], $store->findByUserId('user-1'));
        self::assertSame([$moved], $store->findByUserId('user-2'));
        self::assertSame($moved, $store->findByCredentialId($credentialId));

        $store->delete($credentialId);
        $store->delete($credentialId);

        self::assertNull($store->findByCredentialId($credentialId));
        self::assertSame([], $store->findByUserId('user-2'));
        self::assertSame([$other], $store->findByUserId('user-1'));
    }

    #[Test]
    public function challengeStoreReusesExactTimedDataAndNormalizesMismatchedKey(): void
    {
        $store = new InMemoryChallengeStore(static fn (): int => 1000);
        $data = new ChallengeData('authentication', null, null, 'example.com', 1000, 1010, challenge: 'ch-1');
        $store->store('ch-1', $data, 10);
        self::assertSame($data, $store->consume('ch-1'));

        $mismatch = new ChallengeData('authentication', null, null, 'example.com', 1000, 1010, challenge: 'other');
        $store->store('ch-2', $mismatch, 10);
        $stored = $store->consume('ch-2');
        self::assertNotSame($mismatch, $stored);
        self::assertNotNull($stored);
        self::assertSame('ch-2', $stored->challenge);
        self::assertSame(1000, $stored->createdAt);
        self::assertSame(1010, $stored->expiresAt);
    }

    #[Test]
    public function credentialHelpersReturnNewImmutableInstances(): void
    {
        $credentialId = Base64Url::encode('cred-1');
        $credential = new Credential(
            credentialId: $credentialId,
            userId: 'user-1',
            publicKeyCose: Base64Url::encode('cose-key'),
            signCount: 3,
            createdAt: 1000,
            updatedAt: 1000,
        );

        $withCount = $credential->withSignCount(9, 1500);
        self::assertNotSame($credential, $withCount);
        self::assertSame(3, $credential->signCount);
        self::assertSame(1000, $credential->updatedAt);
        self::assertSame(9, $withCount->signCount);
        self::assertSame(1000, $withCount->createdAt);
        self::assertSame(1500, $withCount->updatedAt);
        self::assertSame($credential->credentialId, $withCount->credentialId);

        $updated = $credential->updated(1600);
        self::assertSame(3, $updated->signCount);
        self::assertSame(1600, $updated->updatedAt);

        $registered = new RegisteredCredential($credentialId, 'user-1', Base64Url::encode('cose-key'));
        self::assertInstanceOf(Credential::class, $registered);
        self::assertSame('user-1', $registered->userId);
        self::assertSame([], $registered->transports);
        self::assertSame('', $registered->aaguid);
    }

    #[Test]
    public function credentialValidationRejectsInvalidValues(): void
    {
        $id = Base64Url::encode('cred-1');
        $key = Base64Url::encode('cose-key');

        foreach ([
            fn () => new Credential('', 'user-1', $key),
            fn () => new Credential('***', 'user-1', $key),
            fn () => new Credential('AB', 'user-1', $key),
            fn () => new Credential('YQ==', 'user-1', $key),
            fn () => new Credential($id, 'user-1', ''),
            fn () => new Credential($id, 'user-1', 'AB'),
            fn () => new Credential($id, '', $key),
            fn () => new Credential($id, 'user-1', $key, signCount: -1),
            fn () => new Credential($id, 'user-1', $key, aaguid: 'ABC'),
            fn () => new Credential($id, 'user-1', $key, aaguid: strtoupper('00112233445566778899aabbccddeeff')),
            fn () => new Credential($id, 'user-1', $key, transports: ['']),
            fn () => new Credential($id, 'user-1', $key, transports: [123]),
            fn () => new Credential($id, 'user-1', $key, createdAt: -1),
            fn () => new Credential($id, 'user-1', $key, updatedAt: -1),
        ] as $call) {
            try {
                $call();
                self::fail('Invalid credential was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $credential = new Credential($id, 'user-1', $key);
        self::assertSame('', $credential->userName);
        self::assertSame('', $credential->displayName);
        self::assertSame(0, $credential->signCount);
    }
}
