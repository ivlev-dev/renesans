<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\AuthStorage\AuthSchema;
use Renesans\AuthStorage\Dialect;
use Renesans\AuthStorage\OAuth2\Server\DatabaseAccessTokenStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseAuthorizationCodeStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseClientStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseRefreshTokenStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\EcKey;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\FamilyRevokedException;
use Renesans\OAuth2\Server\Store\StoreException;
use Renesans\Oidc\Provider\IdTokenIssuer;
use Renesans\Oidc\Provider\InMemoryUserInfoProvider;
use Renesans\Oidc\Provider\OidcIdTokenProvider;
use Renesans\Oidc\Provider\OidcProviderOptions;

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
            self::assertFalse($loadedPublic->requiresPushedAuthorizationRequests());
            self::assertSame([], $loadedPublic->jwks);
            self::assertFalse($loadedPublic->hasJwks());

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
                dpopJkt: 'jkt-code-1',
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
            self::assertSame('jkt-code-1', $found->dpopJkt);
            self::assertFalse($found->isUsed());

            $consumed = $store->consume('code-hash-1');
            self::assertNotNull($consumed);
            self::assertTrue($consumed->isUsed());
            self::assertSame('jkt-code-1', $consumed->dpopJkt);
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
                dpopJkt: 'jkt-access-1',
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
            self::assertSame('jkt-access-1', $found->dpopJkt);
            self::assertTrue($found->isDpopBound());
            self::assertSame(['openid'], $found->scopes->toArray());
            self::assertFalse($found->isRevoked());
            self::assertTrue($found->isUsable($now));

            $unbound = $store->findByHash(TokenGenerator::hash('other-raw'));
            self::assertNotNull($unbound);
            self::assertNull($unbound->dpopJkt);
            self::assertFalse($unbound->isDpopBound());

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
                dpopJkt: 'jkt-refresh-1',
                authTime: 555,
            );
            $store->save($first);

            $loaded = $store->findByToken($raw1);
            self::assertNotNull($loaded);
            self::assertSame('family-1', $loaded->familyId);
            self::assertSame('jkt-refresh-1', $loaded->dpopJkt);
            self::assertSame(555, $loaded->authTime);
            self::assertTrue($loaded->isDpopBound());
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
                dpopJkt: 'jkt-refresh-1',
                authTime: 555,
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
            self::assertSame(555, $next->authTime);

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

    #[Test]
    public function clientStorePersistsPushedAuthorizationRequirementAndJwks(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseClientStore($this->connection, $this->tablePrefix);
            $jwks = [
                ['kty' => 'EC', 'crv' => 'P-256', 'x' => 'x-value', 'y' => 'y-value', 'kid' => 'client-key'],
                ['kty' => 'RSA', 'n' => 'modulus-value', 'e' => 'AQAB', 'kid' => 'backup-key'],
            ];
            $store->save(Client::confidential(
                'par-client',
                'par-secret',
                ['https://par.example/cb'],
                ['openid'],
                ['authorization_code'],
                'PAR Client',
                'client_secret_basic',
                true,
                $jwks,
            ));
            $loaded = $store->find('par-client');
            self::assertNotNull($loaded);
            self::assertTrue($loaded->requiresPushedAuthorizationRequests());
            self::assertTrue($loaded->hasJwks());
            self::assertSame($jwks, $loaded->jwks);
            self::assertTrue($loaded->checkSecret('par-secret'));

            $jwksMap = ['keys' => [['kty' => 'EC', 'crv' => 'P-256', 'x' => 'map-x', 'y' => 'map-y']]];
            $store->save(Client::public(
                'map-client',
                ['https://map.example/cb'],
                requirePushedAuthorizationRequests: true,
                jwks: $jwksMap,
            ));
            $loadedMap = $store->find('map-client');
            self::assertNotNull($loadedMap);
            self::assertTrue($loadedMap->requiresPushedAuthorizationRequests());
            self::assertSame($jwksMap, $loadedMap->jwks);

            $store->save(Client::public('par-client', ['https://par.example/cb']));
            $updated = $store->find('par-client');
            self::assertNotNull($updated);
            self::assertFalse($updated->requiresPushedAuthorizationRequests());
            self::assertSame([], $updated->jwks);
            self::assertFalse($updated->hasJwks());
        });
    }

    #[Test]
    public function clientStoreRejectsCorruptedPushedAuthorizationAndJwksColumns(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseClientStore($this->connection, $this->tablePrefix);
            $table = $this->quotedTable(TableNames::CLIENTS);
            $store->save(Client::public('corrupt-jwks-json', jwks: [['kty' => 'EC']]));
            $this->connection->execute('UPDATE ' . $table . ' SET jwks = ? WHERE client_id = ?', ['{broken', 'corrupt-jwks-json']);
            self::assertNull($store->find('corrupt-jwks-json'));

            $store->save(Client::public('corrupt-jwks-entry', jwks: [['kty' => 'EC']]));
            $this->connection->execute('UPDATE ' . $table . ' SET jwks = ? WHERE client_id = ?', ['{"keys":"not-array"}', 'corrupt-jwks-entry']);
            self::assertNull($store->find('corrupt-jwks-entry'));

            $store->save(Client::public('corrupt-jwks-scalar', jwks: [['kty' => 'EC']]));
            $this->connection->execute('UPDATE ' . $table . ' SET jwks = ? WHERE client_id = ?', ['["scalar"]', 'corrupt-jwks-scalar']);
            self::assertNull($store->find('corrupt-jwks-scalar'));

            $store->save(Client::public('corrupt-par', requirePushedAuthorizationRequests: true));
            $this->connection->execute(
                'UPDATE ' . $table . ' SET require_pushed_authorization_requests = ? WHERE client_id = ?',
                [2, 'corrupt-par'],
            );
            self::assertNull($store->find('corrupt-par'));
            self::assertSame(0, $store->count());
        });
    }

    #[Test]
    public function clientLoadedFromSqlWithParRequirementRejectsDirectAuthorizationRequest(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1_700_000_000;
            $clients = new DatabaseClientStore($this->connection, $this->tablePrefix);
            $clients->save(Client::confidential(
                'par-client',
                'par-secret',
                ['https://par.example/cb'],
                ['openid'],
                ['authorization_code'],
                'PAR Client',
                'client_secret_basic',
                true,
            ));
            $server = new OAuth2Server(
                $clients,
                new DatabaseAuthorizationCodeStore($this->connection, $this->tablePrefix, $clock),
                new DatabaseAccessTokenStore($this->connection, $this->tablePrefix, $clock),
                new DatabaseRefreshTokenStore($this->connection, $this->tablePrefix, $clock),
                new ServerOptions(
                    issuer: 'https://auth.example.com',
                    clock: $clock,
                    allowedScopes: ['openid'],
                ),
            );
            $authorization = $server->authorizationEndpointWithDecision(
                static fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-1'),
            );
            $response = $authorization->handle(new ServerRequest(
                'GET',
                'https://auth.example.com/authorize?' . http_build_query([
                    'response_type' => 'code',
                    'client_id' => 'par-client',
                    'redirect_uri' => 'https://par.example/cb',
                    'scope' => 'openid',
                ]),
            ));
            self::assertSame(400, $response->getStatusCode());
            $body = $this->decodeOAuthJson($response);
            self::assertSame('invalid_request', $body['error']);
            self::assertStringContainsString('Pushed authorization request is required', (string) ($body['error_description'] ?? ''));
        });
    }

    #[Test]
    public function schemaUpgradeAddsOauth2ColumnsAndFailsClosedForLegacyRows(): void
    {
        $this->runCoroutine(function (): void {
            $legacy = $this->createExtraSchema();
            $driver = Dialect::normalizeDriver($this->connection->getDriverName());
            $table = static fn (string $base): string => Dialect::quoteIdentifier($legacy->table($base), $driver);
            $column = static fn (string $name): string => Dialect::quoteIdentifier($name, $driver);
            $legacyColumns = [
                TableNames::CLIENTS => ['require_pushed_authorization_requests', 'jwks'],
                TableNames::AUTHORIZATION_CODES => ['dpop_jkt'],
                TableNames::ACCESS_TOKENS => ['dpop_jkt'],
                TableNames::REFRESH_TOKENS => ['dpop_jkt', 'auth_time'],
            ];

            foreach ($legacyColumns as $base => $columns) {
                foreach ($columns as $columnName) {
                    $this->connection->execute(
                        'ALTER TABLE ' . $table($base) . ' DROP COLUMN ' . $column($columnName),
                    );
                }
            }

            $insertLegacyRows = function () use ($table): void {
                $this->connection->execute(
                    'INSERT INTO ' . $table(TableNames::CLIENTS)
                    . ' (client_id, name, secret_hash, redirect_uris, allowed_grant_types, scopes, confidential, token_endpoint_auth_method)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        'legacy-client',
                        'Legacy Client',
                        null,
                        '["https://legacy.example/cb"]',
                        '["authorization_code","refresh_token"]',
                        '["openid"]',
                        0,
                        'none',
                    ],
                );
                $this->connection->execute(
                    'INSERT INTO ' . $table(TableNames::AUTHORIZATION_CODES)
                    . ' (code_hash, client_id, user_id, redirect_uri, scopes, expires_at, code_challenge, code_challenge_method, nonce, auth_time, created_at, used)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    ['legacy-code', 'legacy-client', 'user-1', 'https://legacy.example/cb', '["openid"]', 2000, null, null, null, null, 1000, 0],
                );
                $this->connection->execute(
                    'INSERT INTO ' . $table(TableNames::ACCESS_TOKENS)
                    . ' (token_hash, client_id, user_id, scopes, expires_at, created_at, token_type, jti, family_id, revoked)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    ['legacy-access', 'legacy-client', 'user-1', '["openid"]', 2000, 1000, 'Bearer', null, null, 0],
                );
                $this->connection->execute(
                    'INSERT INTO ' . $table(TableNames::REFRESH_TOKENS)
                    . ' (token_hash, client_id, user_id, scopes, expires_at, created_at, family_id, parent_token_hash, revoked)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    ['legacy-refresh', 'legacy-client', 'user-1', '["openid"]', 2000, 1000, 'legacy-family', null, 0],
                );
            };

            $insertLegacyRows();
            $clock = static fn (): int => 1000;
            $prefix = $legacy->tablePrefix();
            $clients = new DatabaseClientStore($this->connection, $prefix);
            $codes = new DatabaseAuthorizationCodeStore($this->connection, $prefix, $clock);
            $accessTokens = new DatabaseAccessTokenStore($this->connection, $prefix, $clock);
            $refreshTokens = new DatabaseRefreshTokenStore($this->connection, $prefix, $clock);

            self::assertNull($clients->find('legacy-client'));
            self::assertNull($codes->find('legacy-code'));
            self::assertNull($accessTokens->findByHash('legacy-access'));
            self::assertNull($refreshTokens->findByHash('legacy-refresh'));

            $insertLegacyRows();
            $legacy->upgrade($this->connection);
            $legacy->create($this->connection);
            $legacy->create($this->connection);

            $migratedClients = new DatabaseClientStore($this->connection, $prefix);
            $migratedCodes = new DatabaseAuthorizationCodeStore($this->connection, $prefix, $clock);
            $migratedAccessTokens = new DatabaseAccessTokenStore($this->connection, $prefix, $clock);
            $migratedRefreshTokens = new DatabaseRefreshTokenStore($this->connection, $prefix, $clock);

            $migratedClient = $migratedClients->find('legacy-client');
            self::assertNotNull($migratedClient);
            self::assertFalse($migratedClient->requiresPushedAuthorizationRequests());
            self::assertSame([], $migratedClient->jwks);

            $migratedCode = $migratedCodes->find('legacy-code');
            self::assertNotNull($migratedCode);
            self::assertNull($migratedCode->dpopJkt);

            $migratedAccess = $migratedAccessTokens->findByHash('legacy-access');
            self::assertNotNull($migratedAccess);
            self::assertNull($migratedAccess->dpopJkt);

            $migratedRefresh = $migratedRefreshTokens->findByHash('legacy-refresh');
            self::assertNotNull($migratedRefresh);
            self::assertNull($migratedRefresh->dpopJkt);
            self::assertNull($migratedRefresh->authTime);

            $migratedRefreshTokens->save(new RefreshToken(
                tokenHash: 'migrated-refresh-auth-time',
                clientId: 'legacy-client',
                userId: 'user-1',
                scopes: new ScopeSet(['openid']),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'legacy-family-2',
                authTime: 777,
            ));
            self::assertSame(777, $migratedRefreshTokens->findByHash('migrated-refresh-auth-time')?->authTime);

            $migratedClients->save(Client::public('migrated-par', jwks: [['kty' => 'EC', 'crv' => 'P-256']], requirePushedAuthorizationRequests: true));
            self::assertTrue($migratedClients->find('migrated-par')?->requiresPushedAuthorizationRequests());
            $migratedAccessTokens->save(new AccessToken(
                'migrated-access',
                'migrated-par',
                'user-1',
                new ScopeSet(),
                2000,
                1000,
                'DPoP',
                null,
                null,
                false,
                'jkt-migrated',
            ));
            self::assertSame('jkt-migrated', $migratedAccessTokens->findByHash('migrated-access')?->dpopJkt);
        });
    }

    #[Test]
    public function refreshTokenStorePreservesIdTokenAuthTimeAcrossRefresh(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $key = new EcKey($this->generateEcPem(), 'id-key', Algorithm::ES256);
            $jwtManager = new JwtManager(
                new \Renesans\Jwt\Key\KeySet([$key]),
                new JwtOptions(algorithm: Algorithm::ES256, typ: 'JWT', clock: $clock),
            );
            $providerOptions = new OidcProviderOptions(
                issuer: 'https://auth.example.com',
                idTokenManager: $jwtManager,
                userInfoProvider: new InMemoryUserInfoProvider(),
                jwksKeys: $key,
                signingAlgorithm: 'ES256',
                allowedScopes: ['openid'],
                clock: $clock,
            );
            $clients = new DatabaseClientStore($this->connection, $this->tablePrefix, $clock);
            $clients->save(Client::confidential(
                'id-client',
                'id-secret',
                ['https://client.example/cb'],
                ['openid'],
                ['authorization_code', 'refresh_token'],
            ));
            $codes = new DatabaseAuthorizationCodeStore($this->connection, $this->tablePrefix, $clock);
            $accessTokens = new DatabaseAccessTokenStore($this->connection, $this->tablePrefix, $clock);
            $refreshTokens = new DatabaseRefreshTokenStore($this->connection, $this->tablePrefix, $clock);
            $server = new OAuth2Server(
                $clients,
                $codes,
                $accessTokens,
                $refreshTokens,
                new ServerOptions(
                    issuer: 'https://auth.example.com',
                    clock: $clock,
                    allowedScopes: ['openid'],
                    idTokenProvider: new OidcIdTokenProvider(new IdTokenIssuer($providerOptions)),
                ),
            );
            $authorization = $server->authorizationEndpointWithDecision(
                static fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-1', null, 777),
            );
            $authResponse = $authorization->handle(new ServerRequest(
                'GET',
                'https://auth.example.com/authorize?' . http_build_query([
                    'response_type' => 'code',
                    'client_id' => 'id-client',
                    'redirect_uri' => 'https://client.example/cb',
                    'scope' => 'openid',
                    'state' => 'state-id',
                ]),
            ));
            self::assertSame(302, $authResponse->getStatusCode());
            $query = [];
            parse_str((string) parse_url($authResponse->getHeaderLine('Location'), PHP_URL_QUERY), $query);
            self::assertIsString($query['code'] ?? null);

            $tokenResponse = $server->tokenEndpoint()->handle($this->tokenFormPost([
                'grant_type' => 'authorization_code',
                'code' => $query['code'],
                'redirect_uri' => 'https://client.example/cb',
            ], 'id-client', 'id-secret'));
            self::assertSame(200, $tokenResponse->getStatusCode());
            $tokens = $this->decodeOAuthJson($tokenResponse);
            self::assertSame(777, $jwtManager->validate((string) $tokens['id_token'])->getClaim('auth_time'));
            self::assertSame(777, $refreshTokens->findByToken((string) $tokens['refresh_token'])?->authTime);

            $now += 10;
            $refreshResponse = $server->tokenEndpoint()->handle($this->tokenFormPost([
                'grant_type' => 'refresh_token',
                'refresh_token' => $tokens['refresh_token'],
            ], 'id-client', 'id-secret'));
            self::assertSame(200, $refreshResponse->getStatusCode());
            $refreshed = $this->decodeOAuthJson($refreshResponse);
            self::assertSame(777, $jwtManager->validate((string) $refreshed['id_token'])->getClaim('auth_time'));
            self::assertSame(777, $refreshTokens->findByToken((string) $refreshed['refresh_token'])?->authTime);
        });
    }

    #[Test]
    public function dpopSqlStoresEnforceSenderConstraintEndToEnd(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1_700_000_000;
            $clock = static function () use ($now): int {
                return $now;
            };
            $clients = new DatabaseClientStore($this->connection, $this->tablePrefix);
            $clients->save(Client::confidential(
                'dpop-client',
                'dpop-secret',
                ['https://client.example/cb'],
                ['read', 'write'],
                ['authorization_code', 'refresh_token'],
                'DPoP Client',
            ));
            $codes = new DatabaseAuthorizationCodeStore($this->connection, $this->tablePrefix, $clock);
            $accessTokens = new DatabaseAccessTokenStore($this->connection, $this->tablePrefix, $clock);
            $refreshTokens = new DatabaseRefreshTokenStore($this->connection, $this->tablePrefix, $clock);
            $server = new OAuth2Server(
                $clients,
                $codes,
                $accessTokens,
                $refreshTokens,
                new ServerOptions(
                    issuer: 'https://auth.example.com',
                    clock: $clock,
                    allowedScopes: ['read', 'write'],
                    dpopProofLifetime: 300,
                ),
            );
            $authorization = $server->authorizationEndpointWithDecision(
                static fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-1'),
            );
            $tokenEndpoint = $server->tokenEndpoint();
            $builder = new DpopProofBuilder(new EcKey($this->generateEcPem()));
            $wrongBuilder = new DpopProofBuilder(new EcKey($this->generateEcPem()));
            $jkt = $builder->thumbprint();
            $authResponse = $authorization->handle(new ServerRequest(
                'GET',
                'https://auth.example.com/authorize?' . http_build_query([
                    'response_type' => 'code',
                    'client_id' => 'dpop-client',
                    'redirect_uri' => 'https://client.example/cb',
                    'scope' => 'read write',
                    'state' => 'state-dpop',
                    'dpop_jkt' => $jkt,
                ]),
            ));
            self::assertSame(302, $authResponse->getStatusCode());
            $query = [];
            parse_str((string) parse_url($authResponse->getHeaderLine('Location'), PHP_URL_QUERY), $query);
            self::assertIsString($query['code']);
            $code = $query['code'];
            $storedCode = $codes->find(TokenGenerator::hash($code));
            self::assertNotNull($storedCode);
            self::assertSame($jkt, $storedCode->dpopJkt);

            $tokenParams = [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => 'https://client.example/cb',
            ];
            $missingCodeProof = $tokenEndpoint->handle($this->tokenFormPost($tokenParams, 'dpop-client', 'dpop-secret'));
            self::assertSame(400, $missingCodeProof->getStatusCode());
            self::assertSame('invalid_dpop_proof', $this->decodeOAuthJson($missingCodeProof)['error']);

            $wrongCodeKey = $tokenEndpoint->handle(
                $this->tokenFormPost($tokenParams, 'dpop-client', 'dpop-secret')->withHeader(
                    'DPoP',
                    $wrongBuilder->build('POST', 'https://auth.example.com/token', now: $now),
                ),
            );
            self::assertSame(400, $wrongCodeKey->getStatusCode());
            self::assertSame('invalid_dpop_proof', $this->decodeOAuthJson($wrongCodeKey)['error']);

            $issuedResponse = $tokenEndpoint->handle(
                $this->tokenFormPost($tokenParams, 'dpop-client', 'dpop-secret')->withHeader(
                    'DPoP',
                    $builder->build('POST', 'https://auth.example.com/token', now: $now),
                ),
            );
            self::assertSame(200, $issuedResponse->getStatusCode());
            $issued = $this->decodeOAuthJson($issuedResponse);
            self::assertSame('DPoP', $issued['token_type']);
            self::assertIsString($issued['access_token']);
            self::assertIsString($issued['refresh_token']);

            $storedAccess = $accessTokens->findByToken($issued['access_token']);
            self::assertNotNull($storedAccess);
            self::assertSame($jkt, $storedAccess->dpopJkt);
            self::assertTrue($storedAccess->isDpopBound());
            self::assertSame('DPoP', $storedAccess->tokenType);

            $storedRefresh = $refreshTokens->findByToken($issued['refresh_token']);
            self::assertNotNull($storedRefresh);
            self::assertSame($jkt, $storedRefresh->dpopJkt);
            self::assertTrue($storedRefresh->isDpopBound());

            $refreshParams = [
                'grant_type' => 'refresh_token',
                'refresh_token' => $issued['refresh_token'],
            ];
            $missingRefreshProof = $tokenEndpoint->handle($this->tokenFormPost($refreshParams, 'dpop-client', 'dpop-secret'));
            self::assertSame(400, $missingRefreshProof->getStatusCode());
            self::assertSame('invalid_dpop_proof', $this->decodeOAuthJson($missingRefreshProof)['error']);

            $wrongRefreshKey = $tokenEndpoint->handle(
                $this->tokenFormPost($refreshParams, 'dpop-client', 'dpop-secret')->withHeader(
                    'DPoP',
                    $wrongBuilder->build('POST', 'https://auth.example.com/token', now: $now),
                ),
            );
            self::assertSame(400, $wrongRefreshKey->getStatusCode());
            self::assertSame('invalid_dpop_proof', $this->decodeOAuthJson($wrongRefreshKey)['error']);

            $refreshedResponse = $tokenEndpoint->handle(
                $this->tokenFormPost($refreshParams, 'dpop-client', 'dpop-secret')->withHeader(
                    'DPoP',
                    $builder->build('POST', 'https://auth.example.com/token', now: $now),
                ),
            );
            self::assertSame(200, $refreshedResponse->getStatusCode());
            $refreshed = $this->decodeOAuthJson($refreshedResponse);
            self::assertSame('DPoP', $refreshed['token_type']);
            self::assertSame($jkt, $accessTokens->findByToken($refreshed['access_token'])?->dpopJkt);

            $capture = new class () implements RequestHandlerInterface {
                public ?ServerRequestInterface $request = null;

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    $this->request = $request;

                    return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
                }
            };
            $resourceUrl = 'https://api.example.com/resource?page=1';

            $bearerRejected = $server->bearerMiddleware(['read'])->process(new ServerRequest(
                'GET',
                $resourceUrl,
                ['Authorization' => 'Bearer ' . $issued['access_token']],
            ), $capture);
            self::assertSame(401, $bearerRejected->getStatusCode());
            self::assertSame('invalid_token', $this->decodeOAuthJson($bearerRejected)['error']);

            $dpopMiddleware = $server->dpopMiddleware(['read']);
            $missingResourceProof = $dpopMiddleware->process(new ServerRequest(
                'GET',
                $resourceUrl,
                ['Authorization' => 'DPoP ' . $issued['access_token']],
            ), $capture);
            self::assertSame(401, $missingResourceProof->getStatusCode());
            self::assertSame('invalid_dpop_proof', $this->decodeOAuthJson($missingResourceProof)['error']);

            $wrongResourceKey = $dpopMiddleware->process(new ServerRequest(
                'GET',
                $resourceUrl,
                [
                    'Authorization' => 'DPoP ' . $issued['access_token'],
                    'DPoP' => $wrongBuilder->build('GET', $resourceUrl, accessToken: $issued['access_token'], now: $now),
                ],
            ), $capture);
            self::assertSame(401, $wrongResourceKey->getStatusCode());
            self::assertSame('invalid_dpop_proof', $this->decodeOAuthJson($wrongResourceKey)['error']);

            $accepted = $dpopMiddleware->process(new ServerRequest(
                'GET',
                $resourceUrl,
                [
                    'Authorization' => 'DPoP ' . $issued['access_token'],
                    'DPoP' => $builder->build('GET', $resourceUrl, accessToken: $issued['access_token'], now: $now),
                ],
            ), $capture);
            self::assertSame(200, $accepted->getStatusCode());
            self::assertNotNull($capture->request);
            self::assertSame($jkt, $capture->request->getAttribute('oauth2.dpop_jkt'));
        });
    }

    /**
     * @param array<string, string> $params
     */
    private function tokenFormPost(array $params, string $clientId, string $secret): ServerRequest
    {
        return new ServerRequest(
            'POST',
            'https://auth.example.com/token',
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Authorization' => 'Basic ' . base64_encode(urlencode($clientId) . ':' . urlencode($secret)),
            ],
            http_build_query($params),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeOAuthJson(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $result = [];

        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    private function generateEcPem(): string
    {
        $resource = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertNotFalse($resource);
        $pem = '';
        self::assertTrue(openssl_pkey_export($resource, $pem));

        return $pem;
    }
}
