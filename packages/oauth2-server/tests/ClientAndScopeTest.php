<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\Scope;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\FamilyRevokedException;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;

final class ClientAndScopeTest extends TestCase
{
    #[Test]
    public function confidentialClientHashesSecretAndChecksIt(): void
    {
        $client = Client::confidential(
            'web',
            'super-secret',
            ['https://app.example/cb'],
            ['read'],
            ['authorization_code'],
            'Web Client',
        );

        self::assertTrue($client->isConfidential());
        self::assertFalse($client->isPublic());
        self::assertNotSame('super-secret', $client->secretHash);
        $secretHash = $client->secretHash;
        self::assertNotNull($secretHash);
        self::assertStringStartsWith('$argon2', $secretHash);
        self::assertTrue(password_verify('super-secret', $secretHash));
        self::assertTrue($client->checkSecret('super-secret'));
        $legacy = new Client('legacy', '', hash('sha256', 'legacy-secret'), [], [], [], true);
        self::assertTrue($legacy->checkSecret('legacy-secret'));
        $peppered = Client::confidential('peppered', 'pepper-secret', secretPepper: 'server-pepper');
        self::assertTrue($peppered->checkSecret('pepper-secret', 'server-pepper'));
        self::assertFalse($peppered->checkSecret('pepper-secret'));
        self::assertFalse($peppered->checkSecret('wrong', 'server-pepper'));
        self::assertTrue(Client::confidential('pepper-secret-2', 'abc', secretPepper: 'server-pepper')->checkSecret('abc', 'server-pepper'));
        self::assertTrue($client->checkSecret('super-secret'));
        self::assertFalse($client->checkSecret('wrong'));
        self::assertTrue($client->isAllowedRedirectUri('https://app.example/cb'));
        self::assertFalse($client->isAllowedRedirectUri('https://app.example/cb/'));
        self::assertFalse($client->isAllowedRedirectUri('https://app.example/cb?x=1'));
        self::assertTrue($client->supportsGrant('authorization_code'));
        self::assertFalse($client->supportsGrant('client_credentials'));
        self::assertSame('read', $client->scopeSet()->toString());
    }

    #[Test]
    public function publicClientHasNoSecret(): void
    {
        $client = Client::public('spa', ['https://spa.example/cb'], ['read'], ['authorization_code'], 'SPA');

        self::assertTrue($client->isPublic());
        self::assertFalse($client->isConfidential());
        self::assertNull($client->secretHash);
        self::assertSame('none', $client->tokenEndpointAuthMethod);
        self::assertFalse($client->checkSecret(''));
        self::assertFalse($client->checkSecret('anything'));
    }

    #[Test]
    public function clientConstructorValidatesSecretConfiguration(): void
    {
        try {
            new Client('bad', '', null, [], [], [], true);
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new Client('bad', '', 'hash', [], [], [], false);
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            Client::confidential('bad', '');
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new Client('');
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function clientStoreAddsAndFindsClients(): void
    {
        $store = new InMemoryClientStore();
        $client = Client::public('pub');
        $store->addClient($client);

        self::assertSame(1, $store->count());
        self::assertSame($client, $store->find('pub'));
        self::assertNull($store->find('missing'));

        $store->remove('pub');
        self::assertNull($store->find('pub'));
        self::assertSame(0, $store->count());
    }

    #[Test]
    public function scopeValidatesNameAndNormalizes(): void
    {
        self::assertSame('read', (new Scope('read'))->toString());
        self::assertSame('read', (string) new Scope('read'));

        foreach (['', 'with space', 'comma,scope', "tab\t"] as $invalid) {
            try {
                new Scope($invalid);
                self::fail('Expected exception for ' . $invalid);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function scopeSetSupportsContainsSubsetAndOperations(): void
    {
        $set = ScopeSet::fromString('read  read profile');
        self::assertSame(['read', 'profile'], $set->toArray());
        self::assertSame('read profile', $set->toString());
        self::assertSame('read profile', (string) $set);
        self::assertFalse($set->isEmpty());
        self::assertTrue($set->contains('read'));
        self::assertFalse($set->contains('write'));

        $subset = ScopeSet::fromString('profile');
        self::assertTrue($subset->isSubsetOf($set));
        self::assertFalse($set->isSubsetOf($subset));

        self::assertSame('read', $set->diff($subset)->toString());
        self::assertSame('profile', $set->intersect($subset)->toString());

        self::assertTrue(ScopeSet::fromString('')->isEmpty());
        self::assertTrue((new ScopeSet(['a', new Scope('b')]))->isSubsetOf(ScopeSet::fromString('a b')));
    }

    #[Test]
    public function tokenGeneratorProducesUrlSafeUnexpandedRandomTokens(): void
    {
        $first = TokenGenerator::generate();
        $second = TokenGenerator::generate();

        self::assertNotSame($first, $second);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $first);
        self::assertSame(43, strlen($first));
        self::assertSame(43, strlen(TokenGenerator::generateCode()));
        self::assertSame(hash('sha256', $first), TokenGenerator::hash($first));
        self::assertSame(64, strlen(TokenGenerator::hash($first)));

        try {
            TokenGenerator::generate(8);
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function authorizationCodeStoreExpiresAndConsumesOnce(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemoryAuthorizationCodeStore($clock);
        $code = new AuthorizationCode(
            codeHash: TokenGenerator::hash('code-1'),
            clientId: 'client',
            userId: 'user-1',
            redirectUri: 'https://client.example/cb',
            scopes: ScopeSet::fromString('read'),
            expiresAt: 1010,
            createdAt: 1000,
        );
        $store->save($code);

        self::assertSame($code, $store->find($code->codeHash));
        self::assertTrue($code->requiresPkce() === false);
        self::assertFalse($code->isUsed());

        $consumed = $store->consume($code->codeHash);
        self::assertSame($code, $consumed);
        self::assertTrue($code->isUsed());
        self::assertNull($store->consume($code->codeHash));

        $now = 1010;
        self::assertNull($store->find($code->codeHash));
        self::assertSame(0, $store->count());

        $store->save(new AuthorizationCode(
            codeHash: TokenGenerator::hash('code-2'),
            clientId: 'client',
            userId: 'user-1',
            redirectUri: 'https://client.example/cb',
            scopes: new ScopeSet(),
            expiresAt: 2000,
            createdAt: 1010,
        ));
        self::assertSame(1, $store->count());
        $store->delete(TokenGenerator::hash('code-2'));
        self::assertSame(0, $store->count());
    }

    #[Test]
    public function accessTokenStoreRevokesFamilyAndPurgesExpired(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemoryAccessTokenStore($clock);
        $token = new AccessToken(
            tokenHash: TokenGenerator::hash('raw-a'),
            clientId: 'client',
            userId: 'user-1',
            scopes: ScopeSet::fromString('read'),
            expiresAt: 1010,
            createdAt: 1000,
            familyId: 'family-1',
        );
        $store->save($token);

        self::assertSame($token, $store->findByToken('raw-a'));
        self::assertSame($token, $store->findByHash($token->tokenHash));
        self::assertSame('user-1', $token->subject());
        self::assertTrue($token->isUsable(1000));
        self::assertFalse($token->isUsable(1010));
        self::assertFalse($token->isExpired(1000));
        self::assertFalse($token->isExpired(1001));
        self::assertTrue($token->isExpired(1010));

        $store->revokeFamily('family-1');
        self::assertTrue($token->isRevoked());

        $second = new AccessToken(
            tokenHash: TokenGenerator::hash('raw-b'),
            clientId: 'client',
            userId: null,
            scopes: new ScopeSet(),
            expiresAt: 2000,
            createdAt: 1000,
        );
        $store->save($second);
        $store->revokeByToken('raw-b');
        self::assertTrue($second->isRevoked());
        $store->deleteByHash($second->tokenHash);
        self::assertNull($store->findByHash($second->tokenHash));
        self::assertSame('client', $second->subject());

        $now = 1010;
        self::assertNull($store->findByToken('raw-a'));
        self::assertSame(0, $store->count());
    }

    #[Test]
    public function refreshTokenStoreTracksRotationFamily(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemoryRefreshTokenStore($clock);
        $first = new RefreshToken(
            tokenHash: TokenGenerator::hash('raw-r1'),
            clientId: 'client',
            userId: 'user-1',
            scopes: ScopeSet::fromString('read'),
            expiresAt: 1500,
            createdAt: 1000,
            familyId: TokenGenerator::hash('raw-r1'),
        );
        $second = new RefreshToken(
            tokenHash: TokenGenerator::hash('raw-r2'),
            clientId: 'client',
            userId: 'user-1',
            scopes: ScopeSet::fromString('read'),
            expiresAt: 1500,
            createdAt: 1001,
            familyId: $first->familyId,
            parentTokenHash: $first->tokenHash,
        );
        $store->save($first);
        $store->save($second);

        self::assertSame($first, $store->findByToken('raw-r1'));
        self::assertSame($second, $store->findByHash($second->tokenHash));
        self::assertSame($first->familyId, $second->familyId);
        self::assertSame($first->tokenHash, $second->parentTokenHash);
        self::assertTrue($second->isUsable(1000));

        $store->revokeByToken('raw-r1');
        self::assertTrue($first->isRevoked());
        self::assertFalse($second->isRevoked());

        $store->revokeFamily($first->familyId);
        self::assertTrue($second->isRevoked());

        $store->save(new RefreshToken(
            tokenHash: TokenGenerator::hash('raw-r3'),
            clientId: 'client',
            userId: 'user-1',
            scopes: new ScopeSet(),
            expiresAt: 2000,
            createdAt: 1001,
            familyId: 'family-2',
        ));
        $store->deleteByHash(TokenGenerator::hash('raw-r3'));
        self::assertNull($store->findByToken('raw-r3'));

        $now = 1501;
        self::assertNull($store->findByToken('raw-r1'));
        self::assertNull($store->findByToken('raw-r2'));
        self::assertSame(0, $store->count());
    }

    #[Test]
    public function inMemoryStoresMaintainFamilyIndexAndPurgeExpiredOnSave(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemoryAccessTokenStore($clock);
        $first = new AccessToken(
            tokenHash: TokenGenerator::hash('raw-1'),
            clientId: 'client',
            userId: 'user-1',
            scopes: new ScopeSet(),
            expiresAt: 1005,
            createdAt: 1000,
            familyId: 'family-1',
        );
        $other = new AccessToken(
            tokenHash: TokenGenerator::hash('raw-2'),
            clientId: 'client',
            userId: 'user-1',
            scopes: new ScopeSet(),
            expiresAt: 1010,
            createdAt: 1000,
            familyId: 'family-2',
        );
        $store->save($first);
        $store->save($other);

        $now = 1005;
        self::assertNull($store->findByToken('raw-1'));
        $store->revokeFamily('family-1');
        self::assertFalse($other->isRevoked());

        $replaced = new AccessToken(
            tokenHash: $other->tokenHash,
            clientId: 'client',
            userId: 'user-1',
            scopes: new ScopeSet(),
            expiresAt: 1020,
            createdAt: 1005,
            familyId: 'family-3',
        );
        $store->save($replaced);
        $store->revokeFamily('family-2');
        self::assertFalse($replaced->isRevoked());
        $store->revokeFamily('family-3');
        self::assertTrue($replaced->isRevoked());

        $expired = new AccessToken(
            tokenHash: TokenGenerator::hash('raw-expired'),
            clientId: 'client',
            userId: null,
            scopes: new ScopeSet(),
            expiresAt: 1000,
            createdAt: 1000,
        );
        $store->save($expired);
        self::assertSame(1, $store->count());

        $refreshStore = new InMemoryRefreshTokenStore($clock);
        $refresh = new RefreshToken(
            tokenHash: TokenGenerator::hash('raw-refresh'),
            clientId: 'client',
            userId: 'user-1',
            scopes: new ScopeSet(),
            expiresAt: 1010,
            createdAt: 1000,
            familyId: 'refresh-family',
        );
        $refreshStore->save($refresh);
        $refreshStore->deleteByHash($refresh->tokenHash);
        $refreshStore->revokeFamily('refresh-family');
        self::assertFalse($refresh->isRevoked());
        self::assertSame(0, $refreshStore->count());
    }

    #[Test]
    public function inMemoryRefreshStoreBlocksDescendantsAfterFamilyRevoke(): void
    {
        $clock = static fn (): int => 1000;
        $store = new InMemoryRefreshTokenStore($clock);
        $oldHash = TokenGenerator::hash('rotation-old');
        $store->save(new RefreshToken(
            tokenHash: $oldHash,
            clientId: 'client',
            userId: 'user-1',
            scopes: new ScopeSet(),
            expiresAt: 2000,
            createdAt: 1000,
            familyId: 'rotation-family',
        ));
        self::assertNotNull($store->consumeByHash($oldHash));

        $successorHash = TokenGenerator::hash('rotation-successor');
        $store->save(new RefreshToken(
            tokenHash: $successorHash,
            clientId: 'client',
            userId: 'user-1',
            scopes: new ScopeSet(),
            expiresAt: 2000,
            createdAt: 1000,
            familyId: 'rotation-family',
            parentTokenHash: $oldHash,
        ));
        self::assertFalse($store->findByHash($successorHash)?->isRevoked());

        $store->revokeFamily('rotation-family');
        $blocked = false;

        try {
            $store->save(new RefreshToken(
                tokenHash: TokenGenerator::hash('rotation-descendant'),
                clientId: 'client',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'rotation-family',
                parentTokenHash: $successorHash,
            ));
        } catch (FamilyRevokedException) {
            $blocked = true;
        }

        self::assertTrue($blocked);
        self::assertNull($store->findByHash(TokenGenerator::hash('rotation-descendant')));

        $store->revokeFamily('empty-family');
        $emptyBlocked = false;

        try {
            $store->save(new RefreshToken(
                tokenHash: TokenGenerator::hash('empty-descendant'),
                clientId: 'client',
                userId: null,
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'empty-family',
            ));
        } catch (FamilyRevokedException) {
            $emptyBlocked = true;
        }

        self::assertTrue($emptyBlocked);
    }

    #[Test]
    public function inMemoryAccessStoreBlocksDescendantsAfterFamilyRevoke(): void
    {
        $clock = static fn (): int => 1000;
        $store = new InMemoryAccessTokenStore($clock);
        $store->revokeFamily('access-family');

        $blocked = false;

        try {
            $store->save(new AccessToken(
                tokenHash: TokenGenerator::hash('access-descendant'),
                clientId: 'client',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'access-family',
            ));
        } catch (FamilyRevokedException) {
            $blocked = true;
        }

        self::assertTrue($blocked);
        self::assertNull($store->findByHash(TokenGenerator::hash('access-descendant')));
    }
}
