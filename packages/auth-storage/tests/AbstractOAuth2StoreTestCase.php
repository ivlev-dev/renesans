<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\AuthStorage\AuthSchema;
use Renesans\AuthStorage\OAuth2\Server\DatabaseAccessTokenStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseAuthorizationCodeStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseClientStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseRefreshTokenStore;
use Renesans\AuthStorage\TableNames;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\FamilyRevokedException;
use Renesans\OAuth2\Server\Store\StoreException;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;

abstract class AbstractOAuth2StoreTestCase extends AbstractDatabaseTestCase
{
    #[Test]
    public function schemaCreatesIdempotentlyAndIsolatesPrefixes(): void
    {
        $this->runCoroutine(function (): void {
            $this->schema->create($this->connection);
            $store = new DatabaseClientStore($this->connection, $this->tablePrefix);
            $store->save(Client::public('client-a', ['https://a.example/cb'], ['openid']));

            $other = $this->createExtraSchema();
            $otherStore = new DatabaseClientStore($this->connection, $other->tablePrefix());
            self::assertNull($otherStore->find('client-a'));
            $otherStore->save(Client::public('client-b'));
            self::assertNotNull($store->find('client-a'));
            self::assertNull($store->find('client-b'));

            $other->drop($this->connection);
            self::assertNotNull($store->find('client-a'));
        });
    }

    #[Test]
    public function clientStoreSavesFindsRemovesAndCounts(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseClientStore($this->connection, $this->tablePrefix);
            $confidential = Client::confidential(
                'client-conf',
                'super-secret',
                ['https://example.com/callback'],
                ['openid', 'profile'],
                ['authorization_code', 'refresh_token'],
                'My Client',
                'client_secret_post',
            );
            $public = Client::public('client-pub', ['https://public.example/cb'], ['openid'], ['authorization_code'], 'Public');

            $store->save($confidential);
            $store->addClient($public);
            self::assertSame(2, $store->count());

            $loaded = $store->find('client-conf');
            self::assertNotNull($loaded);
            self::assertSame('client-conf', $loaded->clientId);
            self::assertSame('My Client', $loaded->name);
            self::assertTrue($loaded->confidential);
            self::assertTrue($loaded->checkSecret('super-secret'));
            self::assertFalse($loaded->checkSecret('wrong'));
            self::assertSame(['https://example.com/callback'], $loaded->redirectUris);
            self::assertSame(['authorization_code', 'refresh_token'], $loaded->allowedGrantTypes);
            self::assertSame(['openid', 'profile'], $loaded->scopeSet()->toArray());
            self::assertSame('client_secret_post', $loaded->tokenEndpointAuthMethod);

            $loadedPublic = $store->find('client-pub');
            self::assertNotNull($loadedPublic);
            self::assertTrue($loadedPublic->isPublic());
            self::assertNull($loadedPublic->secretHash);
            self::assertSame('none', $loadedPublic->tokenEndpointAuthMethod);

            self::assertNull($store->find('missing'));
            self::assertNull($store->find(''));

            $store->save($confidential->isPublic() ? $public : Client::public('client-conf', ['https://updated.example/cb'], ['email']));
            $updated = $store->find('client-conf');
            self::assertNotNull($updated);
            self::assertSame(['https://updated.example/cb'], $updated->redirectUris);
            self::assertSame(['email'], $updated->scopeSet()->toArray());
            self::assertSame(2, $store->count());

            $store->remove('client-conf');
            self::assertNull($store->find('client-conf'));
            $store->remove('missing');
            self::assertSame(1, $store->count());
        });
    }

    #[Test]
    public function clientStoreDeletesCorruptedRowsAndWrapsDatabaseErrors(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseClientStore($this->connection, $this->tablePrefix);
            $store->save(Client::confidential('corrupt-client', 'secret'));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::CLIENTS) . ' SET redirect_uris = ? WHERE client_id = ?',
                ['not-json', 'corrupt-client'],
            );
            self::assertNull($store->find('corrupt-client'));
            self::assertSame(0, $store->count());

            $broken = new DatabaseClientStore($this->connection, 'missing_tables_');
            $this->expectException(StoreException::class);
            $broken->find('anything');
        });
    }

    #[Test]
    public function authorizationCodeStoreConsumesOnceAndPurges(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseAuthorizationCodeStore($this->connection, $this->tablePrefix, $clock);
            $code = new AuthorizationCode(
                codeHash: 'code-hash-1',
                clientId: 'client-1',
                userId: 'user-1',
                redirectUri: 'https://example.com/cb',
                scopes: new ScopeSet(['openid', 'profile']),
                expiresAt: 1060,
                codeChallenge: 'challenge',
                codeChallengeMethod: 'S256',
                nonce: 'nonce-1',
                authTime: 990,
                createdAt: 1000,
            );
            $store->save($code);

            $found = $store->find('code-hash-1');
            self::assertNotNull($found);
            self::assertSame('client-1', $found->clientId);
            self::assertSame('user-1', $found->userId);
            self::assertSame(['openid', 'profile'], $found->scopes->toArray());
            self::assertSame('challenge', $found->codeChallenge);
            self::assertSame('S256', $found->codeChallengeMethod);
            self::assertSame('nonce-1', $found->nonce);
            self::assertSame(990, $found->authTime);
            self::assertFalse($found->isUsed());

            $consumed = $store->consume('code-hash-1');
            self::assertNotNull($consumed);
            self::assertTrue($consumed->isUsed());
            self::assertNull($store->consume('code-hash-1'));

            $afterConsume = $store->find('code-hash-1');
            self::assertNotNull($afterConsume);
            self::assertTrue($afterConsume->isUsed());

            $store->save(new AuthorizationCode(
                codeHash: 'expired-code',
                clientId: 'client-1',
                userId: 'user-1',
                redirectUri: 'https://example.com/cb',
                scopes: new ScopeSet(),
                expiresAt: 990,
                createdAt: 900,
            ));
            self::assertNull($store->find('expired-code'));

            $store->save($code);
            $now = 1060;
            self::assertNull($store->find('code-hash-1'));
            self::assertSame(0, $store->count());
            $store->delete('missing');

            self::assertNull($store->find(''));
            self::assertNull($store->consume(''));
            $this->expectException(StoreException::class);
            (new DatabaseAuthorizationCodeStore($this->connection, 'missing_tables_'))->count();
        });
    }

    #[Test]
    public function authorizationCodeStoreDeletesCorruptedRowsAndConsumeExpired(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseAuthorizationCodeStore($this->connection, $this->tablePrefix, $clock);
            $store->save(new AuthorizationCode('code-corrupt', 'client', 'user', 'https://cb', new ScopeSet(), 1060));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::AUTHORIZATION_CODES) . ' SET scopes = ? WHERE code_hash = ?',
                ['{broken', 'code-corrupt'],
            );
            self::assertNull($store->find('code-corrupt'));
            self::assertSame(0, $store->count());

            $store->save(new AuthorizationCode('code-expire', 'client', 'user', 'https://cb', new ScopeSet(), 1060));
            $now = 1060;
            self::assertNull($store->consume('code-expire'));
            self::assertNull($store->find('code-expire'));

            $store->save(new AuthorizationCode('code-cmd-delete', 'client', 'user', 'https://cb', new ScopeSet(), 2000));
            $store->delete('code-cmd-delete');
            self::assertNull($store->find('code-cmd-delete'));
            self::assertSame(0, $store->count());
        });
    }

    #[Test]
    public function accessTokenStoreRevokesFamilyAndPurges(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseAccessTokenStore($this->connection, $this->tablePrefix, $clock);
            $raw = TokenGenerator::generate();
            $hash = TokenGenerator::hash($raw);

            $token = new AccessToken(
                tokenHash: $hash,
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(['openid']),
                expiresAt: 1060,
                createdAt: 1000,
                tokenType: 'Bearer',
                jti: 'jti-1',
                familyId: 'family-1',
            );
            $store->save($token);
            $store->save(new AccessToken(TokenGenerator::hash('other-raw'), 'client-1', 'user-2', new ScopeSet(), 1060, 1000, 'Bearer', 'jti-2', 'family-1'));
            $store->save(new AccessToken(TokenGenerator::hash('third-raw'), 'client-1', 'user-3', new ScopeSet(), 2000, 1000, 'Bearer', 'jti-3', 'family-2'));

            $found = $store->findByToken($raw);
            self::assertNotNull($found);
            self::assertSame($hash, $found->tokenHash);
            self::assertSame('user-1', $found->userId);
            self::assertSame('family-1', $found->familyId);
            self::assertSame('jti-1', $found->jti);
            self::assertSame(['openid'], $found->scopes->toArray());
            self::assertFalse($found->isRevoked());
            self::assertTrue($found->isUsable($now));

            $store->revokeByToken($raw);
            $revoked = $store->findByHash($hash);
            self::assertNotNull($revoked);
            self::assertTrue($revoked->isRevoked());
            self::assertFalse($revoked->isUsable($now));

            $store->revokeFamily('family-1');
            $other = $store->findByHash(TokenGenerator::hash('other-raw'));
            self::assertNotNull($other);
            self::assertTrue($other->isRevoked());
            $third = $store->findByHash(TokenGenerator::hash('third-raw'));
            self::assertNotNull($third);
            self::assertFalse($third->isRevoked());

            $store->deleteByHash($hash);
            self::assertNull($store->findByHash($hash));
            self::assertSame(2, $store->count());

            $now = 1060;
            self::assertNull($store->findByHash(TokenGenerator::hash('other-raw')));
            self::assertSame(1, $store->count());
            $now = 2000;
            $store->purge();
            self::assertSame(0, $store->count());

            $store->save(new AccessToken('expired-save', 'client', null, new ScopeSet(), 1000, 900));
            self::assertNull($store->findByHash('expired-save'));
            self::assertNull($store->findByToken(''));
            $store->revokeByToken('');
            $store->revokeByHash('');
            $store->revokeFamily('');
            $store->deleteByHash('');
            self::assertNull($store->findByHash(''));
            self::assertNull($store->findByToken('raw'));
        });
    }

    #[Test]
    public function accessTokenStoreDeletesCorruptedRowsAndWrapsErrors(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseAccessTokenStore($this->connection, $this->tablePrefix, static fn (): int => 1000);
            $store->save(new AccessToken('corrupt-token', 'client', 'user', new ScopeSet(), 2000, 1000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::ACCESS_TOKENS) . ' SET scopes = ? WHERE token_hash = ?',
                ['not-json', 'corrupt-token'],
            );
            self::assertNull($store->findByHash('corrupt-token'));
            self::assertSame(0, $store->count());

            $this->expectException(StoreException::class);
            (new DatabaseAccessTokenStore($this->connection, 'missing_tables_'))->purge();
        });
    }

    #[Test]
    public function refreshTokenStoreSupportsRotationReuseAndFamilyRevoke(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseRefreshTokenStore($this->connection, $this->tablePrefix, $clock);
            $raw1 = TokenGenerator::generate();
            $hash1 = TokenGenerator::hash($raw1);
            $first = new RefreshToken(
                tokenHash: $hash1,
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(['openid']),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'family-1',
            );
            $store->save($first);

            $loaded = $store->findByToken($raw1);
            self::assertNotNull($loaded);
            self::assertSame('family-1', $loaded->familyId);
            self::assertNull($loaded->parentTokenHash);
            self::assertFalse($loaded->isRevoked());

            $raw2 = TokenGenerator::generate();
            $hash2 = TokenGenerator::hash($raw2);
            $rotated = new RefreshToken(
                tokenHash: $hash2,
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(['openid']),
                expiresAt: 3000,
                createdAt: 1001,
                familyId: 'family-1',
                parentTokenHash: $hash1,
            );
            $store->save($rotated);
            self::assertSame(2, $store->count());

            $store->revokeByHash($hash1);
            $reused = $store->findByToken($raw1);
            self::assertNotNull($reused);
            self::assertTrue($reused->isRevoked());
            self::assertFalse($reused->isUsable($now));
            self::assertSame($hash1, $store->findByHash($hash1)?->tokenHash);

            $next = $store->findByToken($raw2);
            self::assertNotNull($next);
            self::assertSame($hash1, $next->parentTokenHash);

            $store->save(new RefreshToken('other-family-token', 'client', 'user', new ScopeSet(), 3000, 1000, 'family-2'));
            $store->revokeFamily('family-1');
            self::assertTrue($store->findByHash($hash2)?->isRevoked());
            self::assertFalse($store->findByHash('other-family-token')?->isRevoked());

            $store->save(new RefreshToken('revoke-me', 'client', null, new ScopeSet(), 3000, 1000, 'family-3'));
            $store->revokeByToken('plain-token');
            self::assertFalse($store->findByHash('revoke-me')?->isRevoked());
            $plainRaw = TokenGenerator::generate();
            $store->save(new RefreshToken(TokenGenerator::hash($plainRaw), 'client', null, new ScopeSet(), 3000, 1000, 'family-3'));
            $store->revokeByToken($plainRaw);
            self::assertTrue($store->findByToken($plainRaw)?->isRevoked());

            $store->deleteByHash('revoke-me');
            self::assertNull($store->findByHash('revoke-me'));

            $now = 2000;
            self::assertNull($store->findByHash($hash1));
            $now = 3000;
            $store->purge();
            self::assertSame(0, $store->count());

            $store->save(new RefreshToken('expired-save', 'client', null, new ScopeSet(), 1000, 900, 'family-x'));
            self::assertNull($store->findByHash('expired-save'));
            self::assertNull($store->findByHash(''));
            self::assertNull($store->findByToken(''));
            $store->revokeByHash('');
            $store->revokeByToken('');
            $store->revokeFamily('');
            $store->deleteByHash('');
        });
    }

    #[Test]
    public function refreshTokenStoreBlocksDescendantsAfterFamilyRevoke(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseRefreshTokenStore($this->connection, $this->tablePrefix, $clock);
            $oldHash = TokenGenerator::hash('refresh-family-old');
            $store->save(new RefreshToken(
                tokenHash: $oldHash,
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(['openid']),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'family-strict',
            ));

            self::assertNotNull($store->consumeByHash($oldHash));

            $successorHash = TokenGenerator::hash('refresh-family-successor');
            $store->save(new RefreshToken(
                tokenHash: $successorHash,
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(['openid']),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'family-strict',
                parentTokenHash: $oldHash,
            ));
            $successor = $store->findByHash($successorHash);
            self::assertNotNull($successor);
            self::assertFalse($successor->isRevoked());

            $store->revokeFamily('family-strict');

            $blocked = false;
            $descendantHash = TokenGenerator::hash('refresh-family-descendant');

            try {
                $store->save(new RefreshToken(
                    tokenHash: $descendantHash,
                    clientId: 'client-1',
                    userId: 'user-1',
                    scopes: new ScopeSet(['openid']),
                    expiresAt: 2000,
                    createdAt: 1001,
                    familyId: 'family-strict',
                    parentTokenHash: $successorHash,
                ));
            } catch (FamilyRevokedException) {
                $blocked = true;
            }

            self::assertTrue($blocked);
            self::assertNull($store->findByHash($descendantHash));

            $store->revokeFamily('family-empty-revoked');
            $emptyFamilyBlocked = false;

            try {
                $store->save(new RefreshToken(
                    tokenHash: TokenGenerator::hash('refresh-empty-family'),
                    clientId: 'client-1',
                    userId: null,
                    scopes: new ScopeSet(),
                    expiresAt: 2000,
                    createdAt: 1001,
                    familyId: 'family-empty-revoked',
                ));
            } catch (FamilyRevokedException) {
                $emptyFamilyBlocked = true;
            }

            self::assertTrue($emptyFamilyBlocked);

            $otherHash = TokenGenerator::hash('refresh-other-family');
            $store->save(new RefreshToken(
                tokenHash: $otherHash,
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1001,
                familyId: 'family-active',
            ));
            $other = $store->findByHash($otherHash);
            self::assertNotNull($other);
            self::assertFalse($other->isRevoked());
        });
    }

    #[Test]
    public function refreshTokenRevokeFamilyBeforeConcurrentSaveIsFailClosed(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseRefreshTokenStore($this->connection, $this->tablePrefix, $clock);
            $secondStore = new DatabaseRefreshTokenStore(
                $this->connectAnother(static::DRIVER),
                $this->tablePrefix,
                $clock,
            );
            $oldHash = TokenGenerator::hash('refresh-race-old');
            $store->save(new RefreshToken(
                tokenHash: $oldHash,
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'family-race',
            ));
            $descendant = new RefreshToken(
                tokenHash: TokenGenerator::hash('refresh-race-descendant'),
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'family-race',
                parentTokenHash: $oldHash,
            );
            $futures = [
                async(static function () use ($secondStore): void {
                    $secondStore->revokeFamily('family-race');
                }),
                async(static function () use ($store, $descendant): bool {
                    try {
                        $store->save($descendant);

                        return true;
                    } catch (FamilyRevokedException) {
                        return false;
                    }
                }),
            ];

            $results = all($futures)->await();
            self::assertIsBool($results[1]);
            $found = $store->findByHash($descendant->tokenHash);
            self::assertTrue($found === null || $found->isRevoked());
            $storedOld = $store->findByHash($oldHash);
            self::assertNotNull($storedOld);
            self::assertTrue($storedOld->isRevoked());
        });
    }

    #[Test]
    public function accessTokenStoreBlocksDescendantsAfterFamilyRevoke(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseAccessTokenStore($this->connection, $this->tablePrefix, $clock);
            $store->save(new AccessToken(
                tokenHash: TokenGenerator::hash('access-family-first'),
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'access-family-strict',
            ));
            $store->revokeFamily('access-family-strict');

            $blocked = false;
            $descendantHash = TokenGenerator::hash('access-family-descendant');

            try {
                $store->save(new AccessToken(
                    tokenHash: $descendantHash,
                    clientId: 'client-1',
                    userId: 'user-1',
                    scopes: new ScopeSet(),
                    expiresAt: 2000,
                    createdAt: 1000,
                    familyId: 'access-family-strict',
                ));
            } catch (FamilyRevokedException) {
                $blocked = true;
            }

            self::assertTrue($blocked);
            self::assertNull($store->findByHash($descendantHash));

            $other = new AccessToken(
                tokenHash: TokenGenerator::hash('access-family-other'),
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'access-family-active',
            );
            $store->save($other);
            self::assertFalse($store->findByHash($other->tokenHash)?->isRevoked());
        });
    }

    #[Test]
    public function refreshTokenStoreDeletesCorruptedRowsAndWrapsErrors(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseRefreshTokenStore($this->connection, $this->tablePrefix, static fn (): int => 1000);
            $store->save(new RefreshToken('corrupt-refresh', 'client', 'user', new ScopeSet(), 2000, 1000, 'family'));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::REFRESH_TOKENS) . ' SET scopes = ? WHERE token_hash = ?',
                ['not-json', 'corrupt-refresh'],
            );
            self::assertNull($store->findByHash('corrupt-refresh'));
            self::assertSame(0, $store->count());

            $this->expectException(StoreException::class);
            (new DatabaseRefreshTokenStore($this->connection, 'missing_tables_'))->findByHash('x');
        });
    }

    #[Test]
    public function refreshTokenConsumeMarksRevokedOnceAndRejectsExpired(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseRefreshTokenStore($this->connection, $this->tablePrefix, $clock);
            $hash = TokenGenerator::hash('refresh-consume');
            $store->save(new RefreshToken(
                tokenHash: $hash,
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(['openid']),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'family-consume',
            ));

            self::assertNull($store->consumeByHash(''));
            self::assertNull($store->consumeByHash('missing'));
            $consumed = $store->consumeByHash($hash);
            self::assertNotNull($consumed);
            self::assertTrue($consumed->isRevoked());
            self::assertNull($store->consumeByHash($hash));
            self::assertTrue($store->findByHash($hash)?->isRevoked());

            $expiringHash = TokenGenerator::hash('refresh-expiring-consume');
            $store->save(new RefreshToken(
                tokenHash: $expiringHash,
                clientId: 'client-1',
                userId: null,
                scopes: new ScopeSet(),
                expiresAt: 1060,
                createdAt: 1000,
                familyId: 'family-expiring-consume',
            ));
            $now = 1060;
            self::assertNull($store->consumeByHash($expiringHash));
            self::assertNull($store->findByHash($expiringHash));
        });
    }

    #[Test]
    public function refreshTokenConsumeIsAtomicUnderConcurrency(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseRefreshTokenStore($this->connection, $this->tablePrefix, $clock);
            $secondConnection = $this->connectAnother(static::DRIVER);
            $secondStore = new DatabaseRefreshTokenStore($secondConnection, $this->tablePrefix, $clock);
            $hash = TokenGenerator::hash('refresh-concurrent');
            $store->save(new RefreshToken(
                tokenHash: $hash,
                clientId: 'client-1',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'family-concurrent',
            ));
            $futures = [
                async(static fn () => $store->consumeByHash($hash)),
                async(static fn () => $secondStore->consumeByHash($hash)),
            ];

            $results = all($futures)->await();
            $consumed = array_values(array_filter($results, static fn ($token): bool => $token !== null));
            self::assertCount(1, $consumed);
            self::assertTrue($consumed[0]->isRevoked());
            self::assertTrue($store->findByHash($hash)?->isRevoked());
        });
    }

    #[Test]
    public function authorizationCodeConsumeIsAtomicUnderConcurrency(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseAuthorizationCodeStore($this->connection, $this->tablePrefix, $clock);
            $secondConnection = $this->connectAnother(static::DRIVER);
            $secondStore = new DatabaseAuthorizationCodeStore($secondConnection, $this->tablePrefix, $clock);
            $store->save(new AuthorizationCode(
                codeHash: 'code-concurrent',
                clientId: 'client-1',
                userId: 'user-1',
                redirectUri: 'https://example.com/cb',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
            ));
            $futures = [
                async(static fn () => $store->consume('code-concurrent')),
                async(static fn () => $secondStore->consume('code-concurrent')),
            ];

            $results = all($futures)->await();
            $consumed = array_values(array_filter($results, static fn ($code): bool => $code !== null));
            self::assertCount(1, $consumed);
            self::assertTrue($consumed[0]->isUsed());
            self::assertTrue($store->find('code-concurrent')?->isUsed());
        });
    }
}
