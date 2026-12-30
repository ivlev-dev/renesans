<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Auth\ApiToken;
use Renesans\Auth\AuthException;
use Renesans\Auth\EmailVerificationException;
use Renesans\Auth\EmailVerificationToken;
use Renesans\Auth\PasswordResetException;
use Renesans\Auth\PasswordResetToken;
use Renesans\Auth\RememberToken;
use Renesans\AuthStorage\Auth\DatabaseApiTokenStore;
use Renesans\AuthStorage\Auth\DatabaseEmailVerificationStore;
use Renesans\AuthStorage\Auth\DatabasePasswordResetStore;
use Renesans\AuthStorage\Auth\DatabaseRememberTokenStore;
use Renesans\AuthStorage\AuthSchema;
use Renesans\AuthStorage\Dialect;
use Renesans\AuthStorage\TableNames;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;

abstract class AbstractAuthStoreTestCase extends AbstractDatabaseTestCase
{
    #[Test]
    public function rememberTokenStorePersistsFindsDeletesAndCollects(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseRememberTokenStore($this->connection, $this->tablePrefix, $clock);
            $token = new RememberToken('selector-1', 'user-1', 'validator-hash-1', 2000);
            $store->save($token);

            $found = $store->find('selector-1');
            self::assertNotNull($found);
            self::assertSame('selector-1', $found->getSelector());
            self::assertSame('user-1', $found->getUserId());
            self::assertSame('validator-hash-1', $found->getValidatorHash());
            self::assertSame(2000, $found->getExpiresAt());
            self::assertNull($store->find('missing'));
            self::assertNull($store->find(''));
            self::assertNull($store->find("bad\0selector"));
            self::assertSame(1, $store->count());

            $store->save(new RememberToken('selector-1', 'user-2', 'validator-hash-2', 2500));
            self::assertSame('user-2', $store->find('selector-1')?->getUserId());
            self::assertSame(1, $store->count());

            $store->save(new RememberToken('selector-2', 'user-2', 'validator-hash-3', 2500));
            $store->save(new RememberToken('selector-3', 'user-2', 'validator-hash-4', 1500));
            $now = 1600;
            $store->deleteForUser('user-2');
            self::assertNull($store->find('selector-1'));
            self::assertNull($store->find('selector-2'));
            self::assertNull($store->find('selector-3'));
            $store->deleteForUser('');

            $store->save(new RememberToken('expired-selector', 'user-1', 'hash', 1500));
            self::assertNull($store->find('expired-selector'));
            self::assertSame(0, $store->count());

            $store->save($token);
            $store->delete('selector-1');
            self::assertNull($store->find('selector-1'));
            $store->delete('');
            $store->delete("bad\0selector");

            $store->save(new RememberToken('expired-save', 'user-1', 'hash', 900));
            self::assertNull($store->find('expired-save'));

            $now = 1000;
            $store->save(new RememberToken('keep', 'user-1', 'hash', 3000));
            $store->save(new RememberToken('expire-1', 'user-1', 'hash', 1200));
            $store->save(new RememberToken('corrupt', 'user-1', 'hash', 3000));
            $store->save(new RememberToken('corrupt-2', 'user-1', 'hash', 3000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::REMEMBER_TOKENS) . ' SET validator_hash = ? WHERE selector IN (?, ?)',
                ['', 'corrupt', 'corrupt-2'],
            );
            self::assertSame(3, $store->gc(1500));
            self::assertSame(1, $store->count());
            self::assertNotNull($store->find('keep'));

            try {
                $store->save(new RememberToken("bad\0selector", 'user', 'hash', 3000));
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->gc(-1);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(AuthException::class);
            (new DatabaseRememberTokenStore($this->connection, 'missing_tables_'))->find('x');
        });
    }

    #[Test]
    public function apiTokenStorePersistsRevokesTouchesAndCollects(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseApiTokenStore($this->connection, $this->tablePrefix, $clock);
            $token = new ApiToken(
                id: 'token-1',
                name: 'CLI token',
                userId: 'user-1',
                permissions: ['posts:read', 'posts:write'],
                expiresAt: 1200,
                lastUsedAt: null,
                revokedAt: null,
                createdAt: 900,
                metadata: ['client' => 'cli', 'nested' => ['a' => 1]],
                tokenHash: 'hash-1',
                fingerprint: 'fp-1',
            );
            $store->save($token);
            $store->save(new ApiToken('token-2', 'Second', 'user-1', [], 1200, null, null, 950));
            $store->save(new ApiToken('token-3', 'Other user', 'user-2', ['*'], 1200, null, null, 960));

            self::assertSame(3, $store->count());
            $loaded = $store->findBySelector('token-1');
            self::assertNotNull($loaded);
            self::assertSame('CLI token', $loaded->name);
            self::assertSame('user-1', $loaded->userId);
            self::assertSame(['posts:read', 'posts:write'], $loaded->permissions);
            self::assertSame(1200, $loaded->expiresAt);
            self::assertSame(900, $loaded->createdAt);
            self::assertSame(['client' => 'cli', 'nested' => ['a' => 1]], $loaded->metadata);
            self::assertSame('hash-1', $loaded->tokenHash);
            self::assertSame('fp-1', $loaded->fingerprint);
            self::assertEquals($loaded, $store->findById('token-1'));
            self::assertNull($store->findBySelector('missing'));
            self::assertNull($store->findBySelector(''));
            self::assertNull($store->findById("bad\0id"));

            $userTokens = $store->listForUser('user-1');
            self::assertCount(2, $userTokens);
            self::assertSame('token-1', $userTokens[0]->id);
            self::assertSame('token-2', $userTokens[1]->id);
            self::assertSame([], $store->listForUser('missing'));
            self::assertSame([], $store->listForUser(''));

            $store->touchLastUsed('token-1', 1500);
            self::assertSame(1500, $store->findById('token-1')?->lastUsedAt);
            $store->touchLastUsed('token-1', 1510);
            self::assertSame(1500, $store->findById('token-1')?->lastUsedAt);
            $store->touchLastUsed('token-1', 1560);
            self::assertSame(1560, $store->findById('token-1')?->lastUsedAt);
            $store->touchLastUsed('missing', 1500);

            $revoked = $store->revoke('token-1', 1600);
            self::assertNotNull($revoked);
            self::assertSame(1600, $revoked->revokedAt);
            self::assertTrue($revoked->isRevoked());
            $again = $store->revoke('token-1', 1700);
            self::assertSame(1600, $again?->revokedAt);
            self::assertNull($store->revoke('missing', 1700));

            self::assertSame(1, $store->revokeAllForUser('user-1', 1800));
            self::assertSame(0, $store->revokeAllForUser('user-1', 1800));
            self::assertSame(1800, $store->findById('token-2')?->revokedAt);
            self::assertFalse($store->findById('token-3')?->isRevoked());

            $store->save(new ApiToken('expired-token', 'Expired', 'user-1', [], 1000, null, null, 900));
            self::assertNull($store->findBySelector('expired-token'));
            self::assertNull($store->findById('expired-token'));

            $store->save(new ApiToken('expiring-soon', 'Soon', 'user-1', [], 1500, null, null, 1000));
            $now = 1500;
            self::assertNull($store->findById('expiring-soon'));
            self::assertSame([], $store->listForUser('user-1'));
            self::assertNull($store->revoke('token-3', 1800));
            self::assertSame(0, $store->revokeAllForUser('user-3', 1800));

            $store->save(new ApiToken('keep-api', 'Keep', 'user-3', [], 3000, null, null, 1000));
            $store->save(new ApiToken('expire-api', 'Expire', 'user-3', [], 1800, null, null, 1000));
            $store->save(new ApiToken('corrupt-api', 'Corrupt', 'user-3', [], null, null, null, 1000));
            $store->save(new ApiToken('corrupt-api-2', 'Corrupt 2', 'user-3', [], null, null, null, 1000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::API_TOKENS) . ' SET metadata = ? WHERE id IN (?, ?)',
                ['not-json', 'corrupt-api', 'corrupt-api-2'],
            );
            self::assertSame(3, $store->gc(2000));
            self::assertNotNull($store->findById('keep-api'));

            try {
                $store->revoke('keep-api', -1);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->touchLastUsed('keep-api', -1);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->gc(-1);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(AuthException::class);
            (new DatabaseApiTokenStore($this->connection, 'missing_tables_'))->findById('x');
        });
    }

    #[Test]
    public function passwordResetStoreReplacesTokensConsumesOnceAndCollects(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabasePasswordResetStore($this->connection, $this->tablePrefix, $clock);
            $first = new PasswordResetToken('user-1', 'hash-1', 2000, 1000);
            $store->save($first);
            $store->save(new PasswordResetToken('user-1', 'hash-2', 2500, 1001));
            self::assertNull($store->findByTokenHash('hash-1'));
            $loaded = $store->findByTokenHash('hash-2');
            self::assertNotNull($loaded);
            self::assertSame('user-1', $loaded->userId);
            self::assertSame('hash-2', $loaded->tokenHash);
            self::assertSame(2500, $loaded->expiresAt);
            self::assertSame(1001, $loaded->createdAt);
            self::assertNull($store->findByTokenHash('missing'));
            self::assertNull($store->findByTokenHash(''));
            self::assertNull($store->findByTokenHash("bad\0hash"));

            $consumed = $store->consume('hash-2', 1500);
            self::assertNotNull($consumed);
            self::assertSame('hash-2', $consumed->tokenHash);
            self::assertNull($store->consume('hash-2', 1500));
            self::assertNull($store->findByTokenHash('hash-2'));

            $store->save(new PasswordResetToken('user-1', 'hash-exp', 1200, 1000));
            self::assertNotNull($store->findByTokenHash('hash-exp'));
            self::assertNull($store->consume('hash-exp', 1200));
            self::assertNull($store->findByTokenHash('hash-exp'));

            $store->save(new PasswordResetToken('user-2', 'hash-3', 3000, 1000));
            self::assertTrue($store->deleteByTokenHash('hash-3'));
            self::assertFalse($store->deleteByTokenHash('hash-3'));
            self::assertFalse($store->deleteByTokenHash(''));
            self::assertFalse($store->deleteByTokenHash("bad\0hash"));

            $store->save(new PasswordResetToken('user-3', 'hash-a', 3000, 1000));
            $store->save(new PasswordResetToken('user-4', 'hash-b', 3000, 1000));
            $store->deleteForUser('user-3');
            self::assertNull($store->findByTokenHash('hash-a'));
            self::assertNotNull($store->findByTokenHash('hash-b'));
            self::assertTrue($store->deleteByTokenHash('hash-b'));
            $store->deleteForUser('');

            $store->save(new PasswordResetToken('user-5', 'hash-expired-save', 900, 800));
            self::assertNull($store->findByTokenHash('hash-expired-save'));

            $store->save(new PasswordResetToken('user-6', 'hash-keep', 4000, 1000));
            $store->save(new PasswordResetToken('user-7', 'hash-old', 1100, 1000));
            $store->save(new PasswordResetToken('user-8', 'hash-corrupt', 4000, 1000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::PASSWORD_RESET_TOKENS) . ' SET user_id = ? WHERE token_hash = ?',
                ['', 'hash-corrupt'],
            );
            self::assertNull($store->findByTokenHash('hash-corrupt'));
            $store->save(new PasswordResetToken('user-8', 'hash-corrupt', 4000, 1000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::PASSWORD_RESET_TOKENS) . ' SET user_id = ? WHERE token_hash = ?',
                ['', 'hash-corrupt'],
            );
            self::assertSame(2, $store->gc(2000));
            self::assertSame(1, $store->count());

            try {
                $store->gc(-1);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(PasswordResetException::class);
            (new DatabasePasswordResetStore($this->connection, 'missing_tables_'))->findByTokenHash('x');
        });
    }

    #[Test]
    public function emailVerificationStoreReplacesTokensConsumesOnceAndCollects(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseEmailVerificationStore($this->connection, $this->tablePrefix, $clock);
            $store->save(new EmailVerificationToken('user-1', 'hash-1', 2000, 1000));
            $store->save(new EmailVerificationToken('user-1', 'hash-2', 2500, 1001));
            self::assertNull($store->findByTokenHash('hash-1'));
            $loaded = $store->findByTokenHash('hash-2');
            self::assertNotNull($loaded);
            self::assertSame('user-1', $loaded->userId);
            self::assertSame('hash-2', $loaded->tokenHash);
            self::assertSame(2500, $loaded->expiresAt);
            self::assertSame(1001, $loaded->createdAt);
            self::assertNull($store->findByTokenHash('missing'));
            self::assertNull($store->findByTokenHash(''));
            self::assertNull($store->findByTokenHash("bad\0hash"));

            $consumed = $store->consume('hash-2', 1500);
            self::assertNotNull($consumed);
            self::assertSame('hash-2', $consumed->tokenHash);
            self::assertNull($store->consume('hash-2', 1500));
            self::assertNull($store->findByTokenHash('hash-2'));

            $store->save(new EmailVerificationToken('user-1', 'hash-exp', 1200, 1000));
            self::assertNotNull($store->findByTokenHash('hash-exp'));
            self::assertNull($store->consume('hash-exp', 1200));
            self::assertNull($store->findByTokenHash('hash-exp'));

            $store->save(new EmailVerificationToken('user-2', 'hash-3', 3000, 1000));
            self::assertTrue($store->deleteByTokenHash('hash-3'));
            self::assertFalse($store->deleteByTokenHash('hash-3'));
            self::assertFalse($store->deleteByTokenHash(''));
            self::assertFalse($store->deleteByTokenHash("bad\0hash"));

            $store->save(new EmailVerificationToken('user-3', 'hash-a', 3000, 1000));
            $store->save(new EmailVerificationToken('user-4', 'hash-b', 3000, 1000));
            $store->deleteForUser('user-3');
            self::assertNull($store->findByTokenHash('hash-a'));
            self::assertNotNull($store->findByTokenHash('hash-b'));
            self::assertTrue($store->deleteByTokenHash('hash-b'));
            $store->deleteForUser('');

            $store->save(new EmailVerificationToken('user-5', 'hash-expired-save', 900, 800));
            self::assertNull($store->findByTokenHash('hash-expired-save'));

            $store->save(new EmailVerificationToken('user-6', 'hash-keep', 4000, 1000));
            $store->save(new EmailVerificationToken('user-7', 'hash-old', 1100, 1000));
            $store->save(new EmailVerificationToken('user-8', 'hash-corrupt', 4000, 1000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::EMAIL_VERIFICATION_TOKENS) . ' SET user_id = ? WHERE token_hash = ?',
                ['', 'hash-corrupt'],
            );
            self::assertNull($store->findByTokenHash('hash-corrupt'));
            $store->save(new EmailVerificationToken('user-8', 'hash-corrupt', 4000, 1000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::EMAIL_VERIFICATION_TOKENS) . ' SET user_id = ? WHERE token_hash = ?',
                ['', 'hash-corrupt'],
            );
            self::assertSame(2, $store->gc(2000));
            self::assertSame(1, $store->count());

            try {
                $store->gc(-1);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(EmailVerificationException::class);
            (new DatabaseEmailVerificationStore($this->connection, 'missing_tables_'))->findByTokenHash('x');
        });
    }

    #[Test]
    public function rememberTokenConsumeIsAtomicDetectsReuseAndPersistsTombstone(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseRememberTokenStore($this->connection, $this->tablePrefix, $clock);
            $store->save(new RememberToken('consume-1', 'user-1', hash('sha256', 'v1'), 2000));

            self::assertFalse($store->consume('consume-1', hash('sha256', 'wrong'), 1000)->isConsumed());
            self::assertNotNull($store->find('consume-1'));

            $first = $store->consume('consume-1', hash('sha256', 'v1'), 1000);
            self::assertTrue($first->isConsumed());
            self::assertSame('user-1', $first->token?->getUserId());
            self::assertNull($store->find('consume-1'));

            self::assertFalse($store->consume('consume-1', hash('sha256', 'wrong'), 1001)->isReuse());
            self::assertTrue($store->consume('consume-1', hash('sha256', 'v1'), 1001)->isReuse());

            $second = $store->consume('consume-1', hash('sha256', 'v1'), 1001);
            self::assertTrue($second->isReuse());
            self::assertSame('user-1', $second->reusedUserId);

            $store->save(new RememberToken('consume-2', 'user-1', hash('sha256', 'v2'), 2000));
            self::assertNotNull($store->find('consume-2'));
            $store->deleteForUser('user-1');
            self::assertNull($store->find('consume-2'));
            self::assertFalse($store->consume('consume-1', hash('sha256', 'v1'), 1001)->isReuse());
            self::assertFalse($store->consume('consume-1', hash('sha256', 'v1'), 1001)->isReuse());

            $store->save(new RememberToken('expired-consume', 'user-2', hash('sha256', 'v'), 900));
            self::assertFalse($store->consume('expired-consume', hash('sha256', 'v'), 1000)->isConsumed());
            self::assertNull($store->find('expired-consume'));
            self::assertFalse($store->consume('', hash('sha256', 'v'), 1000)->isConsumed());
            self::assertFalse($store->consume("bad\0", hash('sha256', 'v'), 1000)->isConsumed());
            self::assertFalse($store->consume('x', '', 1000)->isConsumed());
        });
    }

    #[Test]
    public function rememberTokenConsumeIsAtomicUnderConcurrency(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseRememberTokenStore($this->connection, $this->tablePrefix, $clock);
            $secondConnection = $this->connectAnother(static::DRIVER);
            $secondStore = new DatabaseRememberTokenStore($secondConnection, $this->tablePrefix, $clock);
            $validatorHash = hash('sha256', 'concurrent-validator');
            $store->save(new RememberToken('remember-concurrent', 'user-1', $validatorHash, 2000));
            $futures = [
                async(static fn () => $store->consume('remember-concurrent', $validatorHash, 1000)),
                async(static fn () => $secondStore->consume('remember-concurrent', $validatorHash, 1000)),
            ];

            $results = all($futures)->await();
            $consumed = array_values(array_filter($results, static fn ($result): bool => $result->isConsumed()));
            $reused = array_values(array_filter($results, static fn ($result): bool => $result->isReuse()));
            self::assertCount(1, $consumed);
            self::assertCount(1, $reused);
            self::assertSame('user-1', $reused[0]->reusedUserId);
            self::assertNull($store->find('remember-concurrent'));
        });
    }

    #[Test]
    public function passwordResetAndEmailVerificationSavesKeepSingleTokenPerUser(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $resetStore = new DatabasePasswordResetStore($this->connection, $this->tablePrefix, $clock);
            $resetSecond = new DatabasePasswordResetStore($this->connectAnother(static::DRIVER), $this->tablePrefix, $clock);
            $emailStore = new DatabaseEmailVerificationStore($this->connection, $this->tablePrefix, $clock);
            $emailSecond = new DatabaseEmailVerificationStore($this->connectAnother(static::DRIVER), $this->tablePrefix, $clock);

            all([
                async(static fn () => $resetStore->save(new PasswordResetToken('race-user', 'race-hash-1', 2000, 1000))),
                async(static fn () => $resetSecond->save(new PasswordResetToken('race-user', 'race-hash-2', 2000, 1001))),
            ])->await();

            $rows = $this->connection->query(
                'SELECT * FROM ' . $this->quotedTable(TableNames::PASSWORD_RESET_TOKENS)
                . ' WHERE user_id = ?',
                ['race-user'],
            )->rows();
            self::assertCount(1, $rows);
            $remaining = $resetStore->findByTokenHash('race-hash-1') ?? $resetStore->findByTokenHash('race-hash-2');
            self::assertNotNull($remaining);

            all([
                async(static fn () => $emailStore->save(new EmailVerificationToken('race-user', 'email-hash-1', 2000, 1000, 'a@example.com'))),
                async(static fn () => $emailSecond->save(new EmailVerificationToken('race-user', 'email-hash-2', 2000, 1001, 'b@example.com'))),
            ])->await();

            $emailRows = $this->connection->query(
                'SELECT * FROM ' . $this->quotedTable(TableNames::EMAIL_VERIFICATION_TOKENS)
                . ' WHERE user_id = ?',
                ['race-user'],
            )->rows();
            self::assertCount(1, $emailRows);
            $emailRemaining = $emailStore->findByTokenHash('email-hash-1') ?? $emailStore->findByTokenHash('email-hash-2');
            self::assertNotNull($emailRemaining);
            self::assertContains($emailRemaining->email, ['a@example.com', 'b@example.com']);
        });
    }

    #[Test]
    public function passwordResetConsumeIsAtomicUnderConcurrency(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabasePasswordResetStore($this->connection, $this->tablePrefix, $clock);
            $secondConnection = $this->connectAnother(static::DRIVER);
            $secondStore = new DatabasePasswordResetStore($secondConnection, $this->tablePrefix, $clock);
            $store->save(new PasswordResetToken('user-1', 'hash-concurrent', 2000, 1000));
            $futures = [
                async(static fn () => $store->consume('hash-concurrent', 1000)),
                async(static fn () => $secondStore->consume('hash-concurrent', 1000)),
            ];

            $results = all($futures)->await();
            $consumed = array_values(array_filter($results, static fn ($token): bool => $token !== null));
            self::assertCount(1, $consumed);
            self::assertSame('hash-concurrent', $consumed[0]->tokenHash);
            self::assertNull($store->findByTokenHash('hash-concurrent'));
        });
    }

    #[Test]
    public function schemaUpgradeCreatesMissingTablesColumnsAndIndexes(): void
    {
        $this->runCoroutine(function (): void {
            $legacy = $this->createExtraSchema();
            $driver = Dialect::normalizeDriver($this->connection->getDriverName());
            $quote = static fn (string $name): string => Dialect::quoteIdentifier($name, $driver);
            $table = static fn (string $base): string => $quote($legacy->table($base));

            $this->connection->execute(
                'DROP TABLE ' . $table(TableNames::REMEMBER_TOKEN_CONSUMED),
            );

            foreach ([
                [TableNames::CLIENTS, ['require_pushed_authorization_requests', 'jwks']],
                [TableNames::AUTHORIZATION_CODES, ['dpop_jkt']],
                [TableNames::ACCESS_TOKENS, ['dpop_jkt']],
                [TableNames::REFRESH_TOKENS, ['dpop_jkt']],
                [TableNames::EMAIL_VERIFICATION_TOKENS, ['email']],
            ] as [$base, $columns]) {
                foreach ($columns as $column) {
                    $this->connection->execute(
                        'ALTER TABLE ' . $table($base) . ' DROP COLUMN ' . $quote($column),
                    );
                }
            }

            $this->dropIndex(
                $legacy,
                TableNames::PASSWORD_RESET_TOKENS,
                $legacy->tablePrefix() . TableNames::PASSWORD_RESET_TOKENS . '_user_id_uidx',
            );
            $this->dropIndex(
                $legacy,
                TableNames::EMAIL_VERIFICATION_TOKENS,
                $legacy->tablePrefix() . TableNames::EMAIL_VERIFICATION_TOKENS . '_user_id_uidx',
            );
            $this->dropIndex(
                $legacy,
                TableNames::ACCESS_TOKENS,
                $legacy->tablePrefix() . TableNames::ACCESS_TOKENS . '_family_id_idx',
            );

            self::assertFalse($this->indexExists(
                $legacy,
                TableNames::PASSWORD_RESET_TOKENS,
                $legacy->tablePrefix() . TableNames::PASSWORD_RESET_TOKENS . '_user_id_uidx',
            ));
            self::assertFalse($this->indexExists(
                $legacy,
                TableNames::ACCESS_TOKENS,
                $legacy->tablePrefix() . TableNames::ACCESS_TOKENS . '_family_id_idx',
            ));

            $this->connection->execute(
                'INSERT INTO ' . $table(TableNames::EMAIL_VERIFICATION_TOKENS)
                . ' (token_hash, user_id, expires_at, created_at) VALUES (?, ?, ?, ?)',
                ['legacy-email-token', 'legacy-user', 2000, 1000],
            );
            $this->connection->execute(
                'INSERT INTO ' . $table(TableNames::CLIENTS)
                . ' (client_id, name, secret_hash, redirect_uris, allowed_grant_types, scopes, confidential, token_endpoint_auth_method)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                ['legacy-client', 'Legacy', null, '[]', '[]', '[]', 0, 'none'],
            );

            $warnings = [];
            $legacy->upgrade($this->connection, false, static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            });
            $legacy->upgrade($this->connection);
            $legacy->create($this->connection);
            self::assertSame([], $warnings);

            self::assertTrue($this->indexExists(
                $legacy,
                TableNames::PASSWORD_RESET_TOKENS,
                $legacy->tablePrefix() . TableNames::PASSWORD_RESET_TOKENS . '_user_id_uidx',
            ));
            self::assertTrue($this->indexExists(
                $legacy,
                TableNames::EMAIL_VERIFICATION_TOKENS,
                $legacy->tablePrefix() . TableNames::EMAIL_VERIFICATION_TOKENS . '_user_id_uidx',
            ));
            self::assertTrue($this->indexExists(
                $legacy,
                TableNames::ACCESS_TOKENS,
                $legacy->tablePrefix() . TableNames::ACCESS_TOKENS . '_family_id_idx',
            ));

            $consumedColumns = $this->columnNames($legacy, TableNames::REMEMBER_TOKEN_CONSUMED);
            self::assertContains('validator_hash', $consumedColumns);
            $emailColumns = $this->columnNames($legacy, TableNames::EMAIL_VERIFICATION_TOKENS);
            self::assertContains('email', $emailColumns);
            $clientColumns = $this->columnNames($legacy, TableNames::CLIENTS);
            self::assertContains('require_pushed_authorization_requests', $clientColumns);
            self::assertContains('jwks', $clientColumns);

            $emailRows = $this->connection->query(
                'SELECT email FROM ' . $table(TableNames::EMAIL_VERIFICATION_TOKENS)
                . ' WHERE token_hash = ?',
                ['legacy-email-token'],
            )->rows();
            self::assertNull($emailRows[0]['email'] ?? null);

            $this->connection->execute(
                'INSERT INTO ' . $table(TableNames::REMEMBER_TOKEN_CONSUMED)
                . ' (selector, user_id, validator_hash, expires_at) VALUES (?, ?, ?, ?)',
                ['legacy-consumed', 'legacy-user', null, 2000],
            );
        });
    }

    #[Test]
    public function schemaUpgradePreservesDuplicatesUntilExplicitDeduplication(): void
    {
        $this->runCoroutine(function (): void {
            $legacy = $this->createExtraSchema();
            $driver = Dialect::normalizeDriver($this->connection->getDriverName());
            $quote = static fn (string $name): string => Dialect::quoteIdentifier($name, $driver);
            $table = static fn (string $base): string => $quote($legacy->table($base));
            $indexName = $legacy->tablePrefix() . TableNames::PASSWORD_RESET_TOKENS . '_user_id_uidx';

            $this->dropIndex($legacy, TableNames::PASSWORD_RESET_TOKENS, $indexName);
            self::assertFalse($this->indexExists($legacy, TableNames::PASSWORD_RESET_TOKENS, $indexName));

            $this->connection->execute(
                'INSERT INTO ' . $table(TableNames::PASSWORD_RESET_TOKENS)
                . ' (token_hash, user_id, expires_at, created_at) VALUES (?, ?, ?, ?), (?, ?, ?, ?), (?, ?, ?, ?)',
                [
                    'dup-old', 'dup-user', 2000, 1000,
                    'dup-newest', 'dup-user', 3000, 2000,
                    'dup-middle', 'dup-user', 2500, 1500,
                ],
            );

            $warnings = [];
            $legacy->upgrade($this->connection, false, static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            });

            self::assertCount(1, $warnings);
            self::assertStringContainsString('duplicate', strtolower($warnings[0]));
            self::assertFalse($this->indexExists($legacy, TableNames::PASSWORD_RESET_TOKENS, $indexName));
            self::assertSame(3, $this->rowCount($legacy, TableNames::PASSWORD_RESET_TOKENS, 'dup-user'));

            $resolvedWarnings = [];
            $legacy->upgrade($this->connection, true, static function (string $message) use (&$resolvedWarnings): void {
                $resolvedWarnings[] = $message;
            });

            self::assertCount(1, $resolvedWarnings);
            self::assertStringContainsString('removed 2', $resolvedWarnings[0]);
            self::assertTrue($this->indexExists($legacy, TableNames::PASSWORD_RESET_TOKENS, $indexName));
            self::assertSame(1, $this->rowCount($legacy, TableNames::PASSWORD_RESET_TOKENS, 'dup-user'));

            $remaining = $this->connection->query(
                'SELECT token_hash FROM ' . $table(TableNames::PASSWORD_RESET_TOKENS)
                . ' WHERE user_id = ?',
                ['dup-user'],
            )->rows();
            self::assertSame('dup-newest', $remaining[0]['token_hash'] ?? null);
        });
    }

    #[Test]
    public function resetAndEmailStoresWorkWithLegacyDuplicateUserIdsAndNoUniqueIndex(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $resetIndex = $this->tablePrefix . TableNames::PASSWORD_RESET_TOKENS . '_user_id_uidx';
            $emailIndex = $this->tablePrefix . TableNames::EMAIL_VERIFICATION_TOKENS . '_user_id_uidx';
            $this->dropIndex($this->schema, TableNames::PASSWORD_RESET_TOKENS, $resetIndex);
            $this->dropIndex($this->schema, TableNames::EMAIL_VERIFICATION_TOKENS, $emailIndex);
            self::assertFalse($this->indexExists($this->schema, TableNames::PASSWORD_RESET_TOKENS, $resetIndex));

            $this->connection->execute(
                'INSERT INTO ' . $this->quotedTable(TableNames::PASSWORD_RESET_TOKENS)
                . ' (token_hash, user_id, expires_at, created_at) VALUES (?, ?, ?, ?), (?, ?, ?, ?)',
                ['legacy-reset-1', 'legacy-user', 2000, 1000, 'legacy-reset-2', 'legacy-user', 2500, 1001],
            );
            $this->connection->execute(
                'INSERT INTO ' . $this->quotedTable(TableNames::EMAIL_VERIFICATION_TOKENS)
                . ' (token_hash, user_id, expires_at, created_at, email) VALUES (?, ?, ?, ?, ?), (?, ?, ?, ?, ?)',
                ['legacy-email-1', 'legacy-user', 2000, 1000, 'old@example.com', 'legacy-email-2', 'legacy-user', 2500, 1001, 'new@example.com'],
            );

            $resetStore = new DatabasePasswordResetStore($this->connection, $this->tablePrefix, $clock);
            $emailStore = new DatabaseEmailVerificationStore($this->connection, $this->tablePrefix, $clock);

            $resetStore->save(new PasswordResetToken('legacy-user', 'fresh-reset', 3000, 1002));
            self::assertSame(1, $this->rowCount($this->schema, TableNames::PASSWORD_RESET_TOKENS, 'legacy-user'));
            self::assertNotNull($resetStore->findByTokenHash('fresh-reset'));
            self::assertNull($resetStore->findByTokenHash('legacy-reset-1'));
            self::assertNull($resetStore->findByTokenHash('legacy-reset-2'));

            $emailStore->save(new EmailVerificationToken('legacy-user', 'fresh-email', 3000, 1002, 'fresh@example.com'));
            self::assertSame(1, $this->rowCount($this->schema, TableNames::EMAIL_VERIFICATION_TOKENS, 'legacy-user'));
            $foundEmail = $emailStore->findByTokenHash('fresh-email');
            self::assertNotNull($foundEmail);
            self::assertSame('fresh@example.com', $foundEmail->email);
            self::assertNull($emailStore->findByTokenHash('legacy-email-1'));
            self::assertNull($emailStore->findByTokenHash('legacy-email-2'));
        });
    }

    /**
     * @return list<string>
     */
    private function columnNames(AuthSchema $schema, string $base): array
    {
        $driver = Dialect::normalizeDriver($this->connection->getDriverName());
        $table = $schema->table($base);

        if ($driver === 'sqlite') {
            $rows = $this->connection->query(
                'PRAGMA table_info(' . Dialect::quoteIdentifier($table, $driver) . ')',
            )->rows();
        } elseif ($driver === 'pgsql') {
            $rows = $this->connection->query(
                'SELECT column_name AS name FROM information_schema.columns'
                . ' WHERE table_schema = current_schema() AND table_name = ?',
                [$table],
            )->rows();
        } else {
            $rows = $this->connection->query(
                'SELECT column_name AS name FROM information_schema.columns'
                . ' WHERE table_schema = DATABASE() AND table_name = ?',
                [$table],
            )->rows();
        }

        $columns = [];
        foreach ($rows as $row) {
            $name = $row['name'] ?? $row['NAME'] ?? $row['column_name'] ?? $row['COLUMN_NAME'] ?? null;
            if (is_string($name)) {
                $columns[] = $name;
            }
        }

        return $columns;
    }

    private function rowCount(AuthSchema $schema, string $base, string $userId): int
    {
        $driver = Dialect::normalizeDriver($this->connection->getDriverName());
        $rows = $this->connection->query(
            'SELECT COUNT(*) AS total FROM ' . Dialect::quoteIdentifier($schema->table($base), $driver)
            . ' WHERE ' . Dialect::quoteIdentifier('user_id', $driver) . ' = ?',
            [$userId],
        )->rows();

        return (int) ($rows[0]['total'] ?? $rows[0]['TOTAL'] ?? 0);
    }

    private function indexExists(AuthSchema $schema, string $base, string $indexName): bool
    {
        $driver = Dialect::normalizeDriver($this->connection->getDriverName());
        $table = $schema->table($base);

        if ($driver === 'sqlite') {
            $rows = $this->connection->query(
                'PRAGMA index_list(' . Dialect::quoteIdentifier($table, $driver) . ')',
            )->rows();
        } elseif ($driver === 'pgsql') {
            $rows = $this->connection->query(
                'SELECT indexname AS name FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ?',
                [$table],
            )->rows();
        } else {
            $rows = $this->connection->query(
                'SELECT index_name AS name FROM information_schema.statistics'
                . ' WHERE table_schema = DATABASE() AND table_name = ?',
                [$table],
            )->rows();
        }

        foreach ($rows as $row) {
            $name = $row['name'] ?? $row['NAME'] ?? $row['index_name'] ?? $row['INDEX_NAME'] ?? null;
            if ($name === $indexName) {
                return true;
            }
        }

        return false;
    }

    private function dropIndex(AuthSchema $schema, string $base, string $indexName): void
    {
        $driver = Dialect::normalizeDriver($this->connection->getDriverName());
        $quotedIndex = Dialect::quoteIdentifier($indexName, $driver);
        $quotedTable = Dialect::quoteIdentifier($schema->table($base), $driver);

        if ($driver === 'mysql') {
            $this->connection->execute('DROP INDEX ' . $quotedIndex . ' ON ' . $quotedTable);

            return;
        }

        $this->connection->execute('DROP INDEX ' . $quotedIndex);
    }
}
