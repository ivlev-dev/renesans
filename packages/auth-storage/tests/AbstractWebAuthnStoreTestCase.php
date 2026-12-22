<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\AuthStorage\WebAuthn\DatabaseChallengeStore;
use Renesans\AuthStorage\WebAuthn\DatabaseCredentialStore;
use Renesans\AuthStorage\TableNames;
use Renesans\WebAuthn\ChallengeData;
use Renesans\WebAuthn\ChallengeException;
use Renesans\WebAuthn\Credential;
use Renesans\WebAuthn\CredentialNotFoundException;
use Renesans\WebAuthn\WebAuthnException;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;

abstract class AbstractWebAuthnStoreTestCase extends AbstractDatabaseTestCase
{
    #[Test]
    public function challengeStoreStoresConsumesOnceAndCleansUp(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseChallengeStore($this->connection, $this->tablePrefix, $clock);
            $data = new ChallengeData(
                challenge: 'ch-1',
                type: 'registration',
                rpId: 'example.com',
                userId: 'user-1',
                allowCredentials: ['cred-1', 'cred-2'],
                createdAt: 0,
                expiresAt: 0,
                metadata: ['userName' => 'alice', 'nested' => ['a' => 1, 'b' => true]],
            );

            $store->store('ch-1', $data, 60);
            self::assertSame(1, $store->count());

            $consumed = $store->consume('ch-1');
            self::assertNotNull($consumed);
            self::assertSame('ch-1', $consumed->challenge);
            self::assertSame('registration', $consumed->type);
            self::assertSame('example.com', $consumed->rpId);
            self::assertSame('user-1', $consumed->userId);
            self::assertSame(['cred-1', 'cred-2'], $consumed->allowCredentials);
            self::assertSame(1000, $consumed->createdAt);
            self::assertSame(1060, $consumed->expiresAt);
            self::assertSame(['userName' => 'alice', 'nested' => ['a' => 1, 'b' => true]], $consumed->metadata);

            self::assertNull($store->consume('ch-1'));
            self::assertSame(0, $store->count());
            self::assertNull($store->consume('missing'));
            self::assertNull($store->consume(''));

            $store->store('ch-2', new ChallengeData(
                challenge: 'ch-2',
                type: 'authentication',
                rpId: 'example.com',
                userId: null,
                allowCredentials: null,
                createdAt: 0,
                expiresAt: 0,
                metadata: [],
            ), 30);
            $now = 1030;
            self::assertNull($store->consume('ch-2'));
            self::assertSame(0, $store->count());

            $store->store('ch-expired', new ChallengeData(
                challenge: 'ch-expired',
                type: 'authentication',
                rpId: 'example.com',
                userId: null,
                allowCredentials: null,
                createdAt: 0,
                expiresAt: 0,
            ), 10);
            self::assertSame(1, $store->cleanup(2000));
            self::assertSame(0, $store->cleanup(2000));

            $store->store('ch-exact', new ChallengeData(
                challenge: 'ch-exact',
                type: 'authentication',
                rpId: 'example.com',
                userId: null,
                allowCredentials: null,
                createdAt: 1030,
                expiresAt: 1040,
            ), 10);
            $stored = $store->consume('ch-exact', 1030);
            self::assertNotNull($stored);
            self::assertSame(1030, $stored->createdAt);
            self::assertSame(1040, $stored->expiresAt);
        });
    }

    #[Test]
    public function challengeStoreValidatesInputAndHandlesCorruptedRows(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseChallengeStore($this->connection, $this->tablePrefix, $clock);
            $data = new ChallengeData(
                challenge: 'ch',
                type: 'registration',
                rpId: 'example.com',
                userId: 'user',
                allowCredentials: null,
                createdAt: 1000,
                expiresAt: 1060,
            );

            foreach ([['', $data, 60], ['ch', $data, 0]] as [$challenge, $challengeData, $ttl]) {
                try {
                    $store->store($challenge, $challengeData, $ttl);
                    self::fail('Expected ChallengeException');
                } catch (ChallengeException) {
                    $this->addToAssertionCount(1);
                }
            }

            $store->store('ch-corrupt', $data, 60);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::WEBAUTHN_CHALLENGES) . ' SET metadata = ? WHERE challenge_hash = ?',
                ['{broken', hash('sha256', 'ch-corrupt')],
            );
            self::assertSame(1, $store->cleanup(2000));

            $store->store('ch-corrupt', $data, 60);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::WEBAUTHN_CHALLENGES) . ' SET metadata = ? WHERE challenge_hash = ?',
                ['{broken', hash('sha256', 'ch-corrupt')],
            );

            try {
                $store->consume('ch-corrupt');
                self::fail('Expected ChallengeException');
            } catch (ChallengeException) {
                $this->addToAssertionCount(1);
            }

            self::assertSame(0, $store->count());
            $this->expectException(ChallengeException::class);
            (new DatabaseChallengeStore($this->connection, 'missing_tables_'))->cleanup(1000);
        });
    }

    #[Test]
    public function credentialStoreSavesIndexesUpdatesAndDeletes(): void
    {
        $this->runCoroutine(function (): void {
            $now = 2000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseCredentialStore($this->connection, $this->tablePrefix, $clock);
            $first = new Credential(
                credentialId: 'AQID',
                userId: 'user-1',
                publicKeyCose: 'BAUG',
                userName: 'alice',
                displayName: 'Alice',
                signCount: 5,
                aaguid: str_repeat('ab', 16),
                transports: ['usb', 'nfc'],
                createdAt: 1000,
                updatedAt: 1000,
                backupEligible: true,
                backupState: false,
            );
            $second = new Credential(
                credentialId: 'BwgJ',
                userId: 'user-1',
                publicKeyCose: 'CgsM',
                createdAt: 1100,
                updatedAt: 1100,
            );
            $store->save($first);
            $store->save($second);
            self::assertSame(2, $store->count());

            $loaded = $store->findByCredentialId('AQID');
            self::assertNotNull($loaded);
            self::assertSame('user-1', $loaded->userId);
            self::assertSame('BAUG', $loaded->publicKeyCose);
            self::assertSame('alice', $loaded->userName);
            self::assertSame('Alice', $loaded->displayName);
            self::assertSame(5, $loaded->signCount);
            self::assertSame(str_repeat('ab', 16), $loaded->aaguid);
            self::assertSame(['usb', 'nfc'], $loaded->transports);
            self::assertSame(1000, $loaded->createdAt);
            self::assertSame(1000, $loaded->updatedAt);
            self::assertTrue($loaded->backupEligible);
            self::assertFalse($loaded->backupState);
            self::assertNull($store->findByCredentialId('missing'));

            $userCredentials = $store->findByUserId('user-1');
            self::assertCount(2, $userCredentials);
            self::assertSame('AQID', $userCredentials[0]->credentialId);
            self::assertSame('BwgJ', $userCredentials[1]->credentialId);
            self::assertSame([], $store->findByUserId('missing-user'));

            $now = 2500;
            $store->updateSignCount('AQID', 9);
            $updated = $store->findByCredentialId('AQID');
            self::assertNotNull($updated);
            self::assertSame(9, $updated->signCount);
            self::assertSame(2500, $updated->updatedAt);

            try {
                $store->updateSignCount('missing', 1);
                self::fail('Expected CredentialNotFoundException');
            } catch (CredentialNotFoundException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->updateSignCount('AQID', -1);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $store->save(new Credential(
                credentialId: 'AQID',
                userId: 'user-2',
                publicKeyCose: 'BAUG',
                createdAt: 1000,
                updatedAt: 2600,
            ));
            self::assertCount(1, $store->findByUserId('user-1'));
            self::assertCount(1, $store->findByUserId('user-2'));
            self::assertSame('user-2', $store->findByCredentialId('AQID')?->userId);

            $store->delete('AQID');
            self::assertNull($store->findByCredentialId('AQID'));
            $store->delete('AQID');
            self::assertSame(1, $store->count());
        });
    }

    #[Test]
    public function credentialStoreHandlesCorruptedRowsAndErrors(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseCredentialStore($this->connection, $this->tablePrefix, static fn (): int => 1000);
            $store->save(new Credential(
                credentialId: 'CQoL',
                userId: 'user-1',
                publicKeyCose: 'DA0O',
                createdAt: 1000,
                updatedAt: 1000,
            ));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::WEBAUTHN_CREDENTIALS) . ' SET transports = ? WHERE credential_id = ?',
                ['not-json', 'CQoL'],
            );

            try {
                $store->findByCredentialId('CQoL');
                self::fail('Expected WebAuthnException');
            } catch (WebAuthnException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->findByUserId('user-1');
                self::fail('Expected WebAuthnException');
            } catch (WebAuthnException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(WebAuthnException::class);
            (new DatabaseCredentialStore($this->connection, 'missing_tables_'))->delete('x');
        });
    }

    #[Test]
    public function challengeConsumeIsAtomicUnderConcurrency(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseChallengeStore($this->connection, $this->tablePrefix, $clock);
            $secondConnection = $this->connectAnother(static::DRIVER);
            $secondStore = new DatabaseChallengeStore($secondConnection, $this->tablePrefix, $clock);
            $data = new ChallengeData(
                challenge: 'ch-concurrent',
                type: 'authentication',
                rpId: 'example.com',
                userId: null,
                allowCredentials: null,
                createdAt: 1000,
                expiresAt: 1060,
            );
            $store->store('ch-concurrent', $data, 60);
            $futures = [
                async(static fn () => $store->consume('ch-concurrent')),
                async(static fn () => $secondStore->consume('ch-concurrent')),
            ];

            $results = all($futures)->await();
            $consumed = array_values(array_filter($results, static fn ($challenge): bool => $challenge !== null));
            self::assertCount(1, $consumed);
            self::assertSame('ch-concurrent', $consumed[0]->challenge);
            self::assertSame(0, $store->count());
        });
    }
}
