<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\FamilyRevokedException;
use Renesans\OAuth2\Server\Store\Redis\RedisAccessTokenStore;
use Renesans\OAuth2\Server\Store\Redis\RedisAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\Redis\RedisClientStore;
use Renesans\OAuth2\Server\Store\Redis\RedisRefreshTokenStore;
use Renesans\OAuth2\Server\Store\StoreException;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;
use Renesans\Redis\Tests\RedisTestCase;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class RedisOAuth2StoreTest extends RedisTestCase
{
    private function prefix(string $suffix = ''): string
    {
        return $this->keyPrefix . 'oauth2:' . $suffix;
    }

    #[Test]
    public function clientStorePersistsClientFieldsAndIsolatesPrefixes(): void
    {
        $client = $this->createClient();
        $store = new RedisClientStore($client, $this->prefix());
        $other = new RedisClientStore($client, $this->prefix('other:'));
        $confidential = Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback', 'https://client.example/callback2'],
            ['openid', 'profile', 'email'],
            ['authorization_code', 'refresh_token'],
            'Web App',
            'client_secret_post',
        );
        $public = Client::public(
            'spa',
            ['https://spa.example/callback'],
            ['read', 'write'],
            ['authorization_code'],
            'SPA',
        );

        $result = $this->runInCoroutine(function () use ($store, $other, $client, $confidential, $public): array {
            $missing = $store->find('missing');
            $empty = $store->find('');
            $store->addClient($confidential);
            $store->save($public);
            $foundConfidential = $store->find('web-app');
            $foundPublic = $store->find('spa');
            $otherMissing = $other->find('web-app');
            $other->save(new Client('web-app', 'Other Web'));
            $otherFound = $other->find('web-app');
            $originalAfterOther = $store->find('web-app');
            $store->remove('web-app');
            $otherAfterRemove = $other->find('web-app');
            $count = $store->count();
            $otherCount = $other->count();
            $client->set($this->prefix() . 'client:corrupt', 'garbage');
            $corrupt = $store->find('corrupt');
            $corruptExists = $client->exists($this->prefix() . 'client:corrupt');

            return [
                'missing' => $missing,
                'empty' => $empty,
                'confidential' => $foundConfidential,
                'public' => $foundPublic,
                'otherMissing' => $otherMissing,
                'otherFound' => $otherFound,
                'originalAfterOther' => $originalAfterOther,
                'otherAfterRemove' => $otherAfterRemove,
                'count' => $count,
                'otherCount' => $otherCount,
                'corrupt' => $corrupt,
                'corruptExists' => $corruptExists,
            ];
        });

        self::assertNull($result['missing']);
        self::assertNull($result['empty']);
        self::assertInstanceOf(Client::class, $result['confidential']);
        $found = $result['confidential'];
        self::assertSame('web-app', $found->clientId);
        self::assertSame('Web App', $found->name);
        $secretHash = $found->secretHash;
        self::assertNotNull($secretHash);
        self::assertStringStartsWith('$argon2', $secretHash);
        self::assertSame(['https://client.example/callback', 'https://client.example/callback2'], $found->redirectUris);
        self::assertSame(['authorization_code', 'refresh_token'], $found->allowedGrantTypes);
        self::assertSame(['openid', 'profile', 'email'], $found->scopeSet()->toArray());
        self::assertTrue($found->confidential);
        self::assertSame('client_secret_post', $found->tokenEndpointAuthMethod);
        self::assertTrue($found->checkSecret('app-secret'));
        self::assertFalse($found->checkSecret('wrong'));
        self::assertInstanceOf(Client::class, $result['public']);
        self::assertTrue($result['public']->isPublic());
        self::assertNull($result['public']->secretHash);
        self::assertSame('none', $result['public']->tokenEndpointAuthMethod);
        self::assertNull($result['otherMissing']);
        self::assertInstanceOf(Client::class, $result['otherFound']);
        self::assertSame('Other Web', $result['otherFound']->name);
        self::assertInstanceOf(Client::class, $result['originalAfterOther']);
        self::assertSame('Web App', $result['originalAfterOther']->name);
        self::assertInstanceOf(Client::class, $result['otherAfterRemove']);
        self::assertSame(1, $result['count']);
        self::assertSame(1, $result['otherCount']);
        self::assertNull($result['corrupt']);
        self::assertSame(0, $result['corruptExists']);
    }

    #[Test]
    public function authorizationCodeStorePersistsConsumesExpiresAndPurges(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new RedisAuthorizationCodeStore($client, $this->prefix(), $clock);
        $code = new AuthorizationCode(
            codeHash: TokenGenerator::hash('code-1'),
            clientId: 'web-app',
            userId: 'user-1',
            redirectUri: 'https://client.example/callback',
            scopes: ScopeSet::fromString('openid profile'),
            expiresAt: 1100,
            codeChallenge: 'challenge',
            codeChallengeMethod: 'S256',
            nonce: 'nonce-1',
            authTime: 999,
            createdAt: 1000,
        );

        $result = $this->runInCoroutine(function () use ($store, $client, $code, &$now): array {
            $missing = $store->find('missing');
            $emptyFind = $store->find('');
            $emptyConsume = $store->consume('');
            $store->save($code);
            $found = $store->find($code->codeHash);
            $consumed = $store->consume($code->codeHash);
            $consumedAgain = $store->consume($code->codeHash);
            $foundAfterConsume = $store->find($code->codeHash);
            $store->delete($code->codeHash);
            $afterDelete = $store->find($code->codeHash);

            $second = new AuthorizationCode(
                codeHash: TokenGenerator::hash('code-2'),
                clientId: 'web-app',
                userId: 'user-2',
                redirectUri: 'https://client.example/callback',
                scopes: new ScopeSet(),
                expiresAt: 1200,
                createdAt: 1000,
            );
            $store->save($second);
            $countBeforeExpiry = $store->count();
            $now = 1200;
            $expired = $store->find($second->codeHash);
            $existsAfterExpiry = $client->exists($this->prefix() . 'code:' . $second->codeHash);
            $countAfterExpiry = $store->count();

            $third = new AuthorizationCode(
                codeHash: TokenGenerator::hash('code-3'),
                clientId: 'web-app',
                userId: 'user-3',
                redirectUri: 'https://client.example/callback',
                scopes: new ScopeSet(),
                expiresAt: 1300,
                createdAt: 1200,
            );
            $store->save($third);
            $now = 1300;
            $store->purge();
            $purgedExists = $client->exists($this->prefix() . 'code:' . $third->codeHash);
            $countAfterPurge = $store->count();

            $expiredAtSave = new AuthorizationCode(
                codeHash: TokenGenerator::hash('code-4'),
                clientId: 'web-app',
                userId: 'user-4',
                redirectUri: 'https://client.example/callback',
                scopes: new ScopeSet(),
                expiresAt: 1300,
                createdAt: 1300,
            );
            $store->save($expiredAtSave);
            $expiredAtSaveExists = $client->exists($this->prefix() . 'code:' . $expiredAtSave->codeHash);

            return [
                'missing' => $missing,
                'emptyFind' => $emptyFind,
                'emptyConsume' => $emptyConsume,
                'found' => $found,
                'consumed' => $consumed,
                'consumedAgain' => $consumedAgain,
                'foundAfterConsume' => $foundAfterConsume,
                'afterDelete' => $afterDelete,
                'countBeforeExpiry' => $countBeforeExpiry,
                'expired' => $expired,
                'existsAfterExpiry' => $existsAfterExpiry,
                'countAfterExpiry' => $countAfterExpiry,
                'purgedExists' => $purgedExists,
                'countAfterPurge' => $countAfterPurge,
                'expiredAtSaveExists' => $expiredAtSaveExists,
            ];
        });

        self::assertNull($result['missing']);
        self::assertNull($result['emptyFind']);
        self::assertNull($result['emptyConsume']);
        self::assertInstanceOf(AuthorizationCode::class, $result['found']);
        $found = $result['found'];
        self::assertSame($code->codeHash, $found->codeHash);
        self::assertSame('web-app', $found->clientId);
        self::assertSame('user-1', $found->userId);
        self::assertSame('https://client.example/callback', $found->redirectUri);
        self::assertSame(['openid', 'profile'], $found->scopes->toArray());
        self::assertSame(1100, $found->expiresAt);
        self::assertSame('challenge', $found->codeChallenge);
        self::assertSame('S256', $found->codeChallengeMethod);
        self::assertSame('nonce-1', $found->nonce);
        self::assertSame(999, $found->authTime);
        self::assertSame(1000, $found->createdAt);
        self::assertFalse($found->isUsed());
        self::assertTrue($found->requiresPkce());
        self::assertInstanceOf(AuthorizationCode::class, $result['consumed']);
        self::assertTrue($result['consumed']->isUsed());
        self::assertNull($result['consumedAgain']);
        self::assertInstanceOf(AuthorizationCode::class, $result['foundAfterConsume']);
        self::assertTrue($result['foundAfterConsume']->isUsed());
        self::assertNull($result['afterDelete']);
        self::assertSame(1, $result['countBeforeExpiry']);
        self::assertNull($result['expired']);
        self::assertSame(0, $result['existsAfterExpiry']);
        self::assertSame(0, $result['countAfterExpiry']);
        self::assertSame(0, $result['purgedExists']);
        self::assertSame(0, $result['countAfterPurge']);
        self::assertSame(0, $result['expiredAtSaveExists']);
    }

    #[Test]
    public function accessTokenStorePersistsRevokesFamilyAndPurges(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new RedisAccessTokenStore($client, $this->prefix(), $clock);
        $raw = 'raw-access-1';
        $hash = TokenGenerator::hash($raw);
        $token = new AccessToken(
            tokenHash: $hash,
            clientId: 'web-app',
            userId: 'user-1',
            scopes: ScopeSet::fromString('openid profile'),
            expiresAt: 1100,
            createdAt: 1000,
            tokenType: 'Bearer',
            jti: 'jti-1',
            familyId: 'family-1',
        );

        $result = $this->runInCoroutine(function () use ($store, $client, $token, $raw, $hash, $clock, &$now): array {
            $missing = $store->findByHash('missing');
            $emptyHash = $store->findByHash('');
            $emptyToken = $store->findByToken('');
            $store->save($token);
            $freshStore = new RedisAccessTokenStore($client, $this->prefix(), $clock);
            $found = $freshStore->findByToken($raw);
            $foundByHash = $freshStore->findByHash($hash);

            $familyToken = new AccessToken(
                tokenHash: TokenGenerator::hash('raw-access-2'),
                clientId: 'web-app',
                userId: 'user-1',
                scopes: ScopeSet::fromString('openid'),
                expiresAt: 1100,
                createdAt: 1001,
                familyId: 'family-1',
            );
            $store->save($familyToken);
            $familyKey = $this->prefix() . 'access_family:family-1';
            $familyMembersBefore = $client->command('SCARD', $familyKey);
            $store->revokeByToken($raw);
            $foundRevoked = $store->findByToken($raw);
            $foundFamilyActive = $store->findByHash($familyToken->tokenHash);
            $store->revokeFamily('family-1');
            $foundFamilyRevoked = $store->findByHash($familyToken->tokenHash);
            $familyExistsAfterRevoke = $client->exists($familyKey);

            $replacedHash = TokenGenerator::hash('raw-access-replaced');
            $store->save(new AccessToken(
                tokenHash: $replacedHash,
                clientId: 'web-app',
                userId: 'user-2',
                scopes: new ScopeSet(),
                expiresAt: 1200,
                createdAt: 1002,
                familyId: 'family-old',
            ));
            $replacement = new AccessToken(
                tokenHash: $replacedHash,
                clientId: 'web-app',
                userId: 'user-2',
                scopes: new ScopeSet(),
                expiresAt: 1200,
                createdAt: 1003,
                familyId: 'family-new',
            );
            $store->save($replacement);
            $store->revokeFamily('family-old');
            $replacementAfterOldRevoke = $store->findByHash($replacedHash);
            $store->revokeFamily('family-new');
            $replacementAfterNewRevoke = $store->findByHash($replacedHash);

            $deleteHash = TokenGenerator::hash('raw-access-delete');
            $store->save(new AccessToken(
                tokenHash: $deleteHash,
                clientId: 'web-app',
                userId: 'user-3',
                scopes: new ScopeSet(),
                expiresAt: 1200,
                createdAt: 1004,
                familyId: 'family-delete',
            ));
            $store->deleteByHash($deleteHash);
            $deleted = $store->findByHash($deleteHash);
            $deleteFamilyExists = $client->exists($this->prefix() . 'access_family:family-delete');

            $expiringHash = TokenGenerator::hash('raw-access-expiring');
            $store->save(new AccessToken(
                tokenHash: $expiringHash,
                clientId: 'web-app',
                userId: 'user-4',
                scopes: new ScopeSet(),
                expiresAt: 1250,
                createdAt: 1000,
                familyId: 'family-expiring',
            ));
            $now = 1250;
            $expired = $store->findByHash($expiringHash);
            $expiringFamilyExists = $client->exists($this->prefix() . 'access_family:family-expiring');
            $countAfterExpiry = $store->count();

            $store->save(new AccessToken(
                tokenHash: TokenGenerator::hash('raw-access-purge'),
                clientId: 'web-app',
                userId: 'user-5',
                scopes: new ScopeSet(),
                expiresAt: 1350,
                createdAt: 1250,
                familyId: 'family-purge',
            ));
            $now = 1350;
            $store->purge();
            $purgeFamilyExists = $client->exists($this->prefix() . 'access_family:family-purge');
            $countAfterPurge = $store->count();

            $expiredAtSaveHash = TokenGenerator::hash('raw-access-expired-save');
            $store->save(new AccessToken(
                tokenHash: $expiredAtSaveHash,
                clientId: 'web-app',
                userId: 'user-6',
                scopes: new ScopeSet(),
                expiresAt: 1350,
                createdAt: 1350,
                familyId: 'family-expired-save',
            ));
            $expiredAtSaveExists = $client->exists($this->prefix() . 'access:' . $expiredAtSaveHash);

            return [
                'missing' => $missing,
                'emptyHash' => $emptyHash,
                'emptyToken' => $emptyToken,
                'found' => $found,
                'foundByHash' => $foundByHash,
                'familyMembersBefore' => $familyMembersBefore,
                'foundRevoked' => $foundRevoked,
                'foundFamilyActive' => $foundFamilyActive,
                'foundFamilyRevoked' => $foundFamilyRevoked,
                'familyExistsAfterRevoke' => $familyExistsAfterRevoke,
                'replacementAfterOldRevoke' => $replacementAfterOldRevoke,
                'replacementAfterNewRevoke' => $replacementAfterNewRevoke,
                'deleted' => $deleted,
                'deleteFamilyExists' => $deleteFamilyExists,
                'expired' => $expired,
                'expiringFamilyExists' => $expiringFamilyExists,
                'countAfterExpiry' => $countAfterExpiry,
                'purgeFamilyExists' => $purgeFamilyExists,
                'countAfterPurge' => $countAfterPurge,
                'expiredAtSaveExists' => $expiredAtSaveExists,
            ];
        });

        self::assertNull($result['missing']);
        self::assertNull($result['emptyHash']);
        self::assertNull($result['emptyToken']);
        self::assertInstanceOf(AccessToken::class, $result['found']);
        $found = $result['found'];
        self::assertSame($hash, $found->tokenHash);
        self::assertSame('web-app', $found->clientId);
        self::assertSame('user-1', $found->userId);
        self::assertSame(['openid', 'profile'], $found->scopes->toArray());
        self::assertSame(1100, $found->expiresAt);
        self::assertSame(1000, $found->createdAt);
        self::assertSame('Bearer', $found->tokenType);
        self::assertSame('jti-1', $found->jti);
        self::assertSame('family-1', $found->familyId);
        self::assertFalse($found->isRevoked());
        self::assertInstanceOf(AccessToken::class, $result['foundByHash']);
        self::assertSame($hash, $result['foundByHash']->tokenHash);
        self::assertSame(2, $result['familyMembersBefore']);
        self::assertTrue($result['foundRevoked']->isRevoked());
        self::assertFalse($result['foundFamilyActive']->isRevoked());
        self::assertTrue($result['foundFamilyRevoked']->isRevoked());
        self::assertSame(0, $result['familyExistsAfterRevoke']);
        self::assertFalse($result['replacementAfterOldRevoke']->isRevoked());
        self::assertTrue($result['replacementAfterNewRevoke']->isRevoked());
        self::assertNull($result['deleted']);
        self::assertSame(0, $result['deleteFamilyExists']);
        self::assertNull($result['expired']);
        self::assertSame(0, $result['expiringFamilyExists']);
        self::assertSame(0, $result['countAfterExpiry']);
        self::assertSame(0, $result['purgeFamilyExists']);
        self::assertSame(0, $result['countAfterPurge']);
        self::assertSame(0, $result['expiredAtSaveExists']);
    }

    #[Test]
    public function refreshTokenStoreHandlesRotationFamilyReuseAndPurge(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new RedisRefreshTokenStore($client, $this->prefix(), $clock);
        $firstRaw = 'raw-refresh-1';
        $firstHash = TokenGenerator::hash($firstRaw);
        $familyId = $firstHash;
        $first = new RefreshToken(
            tokenHash: $firstHash,
            clientId: 'web-app',
            userId: 'user-1',
            scopes: ScopeSet::fromString('openid profile'),
            expiresAt: 1500,
            createdAt: 1000,
            familyId: $familyId,
        );

        $result = $this->runInCoroutine(function () use ($store, $client, $first, $firstRaw, $firstHash, $familyId, $clock, &$now): array {
            $missing = $store->findByHash('missing');
            $emptyHash = $store->findByHash('');
            $emptyToken = $store->findByToken('');
            $store->save($first);
            $freshStore = new RedisRefreshTokenStore($client, $this->prefix(), $clock);
            $found = $freshStore->findByToken($firstRaw);
            $store->revokeByToken($firstRaw);
            $revokedFirst = $store->findByHash($firstHash);

            $secondRaw = 'raw-refresh-2';
            $secondHash = TokenGenerator::hash($secondRaw);
            $second = new RefreshToken(
                tokenHash: $secondHash,
                clientId: 'web-app',
                userId: 'user-1',
                scopes: ScopeSet::fromString('openid'),
                expiresAt: 1500,
                createdAt: 1001,
                familyId: $familyId,
                parentTokenHash: $firstHash,
            );
            $store->save($second);
            $foundSecond = $store->findByToken($secondRaw);
            $familyKey = $this->prefix() . 'refresh_family:' . $familyId;
            $familyMembers = $client->command('SCARD', $familyKey);
            $store->revokeFamily($familyId);
            $firstAfterFamilyRevoke = $store->findByHash($firstHash);
            $secondAfterFamilyRevoke = $store->findByHash($secondHash);
            $familyExistsAfterRevoke = $client->exists($familyKey);

            $deleteHash = TokenGenerator::hash('raw-refresh-delete');
            $store->save(new RefreshToken(
                tokenHash: $deleteHash,
                clientId: 'web-app',
                userId: 'user-2',
                scopes: new ScopeSet(),
                expiresAt: 1600,
                createdAt: 1002,
                familyId: 'family-delete',
            ));
            $store->deleteByHash($deleteHash);
            $deleted = $store->findByHash($deleteHash);
            $deleteFamilyExists = $client->exists($this->prefix() . 'refresh_family:family-delete');

            $expiringHash = TokenGenerator::hash('raw-refresh-expiring');
            $store->save(new RefreshToken(
                tokenHash: $expiringHash,
                clientId: 'web-app',
                userId: 'user-3',
                scopes: new ScopeSet(),
                expiresAt: 1700,
                createdAt: 1000,
                familyId: 'family-expiring',
            ));
            $now = 1700;
            $expired = $store->findByHash($expiringHash);
            $expiringFamilyExists = $client->exists($this->prefix() . 'refresh_family:family-expiring');
            $countAfterExpiry = $store->count();

            $store->save(new RefreshToken(
                tokenHash: TokenGenerator::hash('raw-refresh-purge'),
                clientId: 'web-app',
                userId: 'user-4',
                scopes: new ScopeSet(),
                expiresAt: 1800,
                createdAt: 1700,
                familyId: 'family-purge',
            ));
            $now = 1800;
            $store->purge();
            $purgeFamilyExists = $client->exists($this->prefix() . 'refresh_family:family-purge');
            $countAfterPurge = $store->count();

            $expiredAtSaveHash = TokenGenerator::hash('raw-refresh-expired-save');
            $store->save(new RefreshToken(
                tokenHash: $expiredAtSaveHash,
                clientId: 'web-app',
                userId: 'user-5',
                scopes: new ScopeSet(),
                expiresAt: 1800,
                createdAt: 1800,
                familyId: 'family-expired-save',
            ));
            $expiredAtSaveExists = $client->exists($this->prefix() . 'refresh:' . $expiredAtSaveHash);

            return [
                'missing' => $missing,
                'emptyHash' => $emptyHash,
                'emptyToken' => $emptyToken,
                'found' => $found,
                'revokedFirst' => $revokedFirst,
                'foundSecond' => $foundSecond,
                'familyMembers' => $familyMembers,
                'firstAfterFamilyRevoke' => $firstAfterFamilyRevoke,
                'secondAfterFamilyRevoke' => $secondAfterFamilyRevoke,
                'familyExistsAfterRevoke' => $familyExistsAfterRevoke,
                'deleted' => $deleted,
                'deleteFamilyExists' => $deleteFamilyExists,
                'expired' => $expired,
                'expiringFamilyExists' => $expiringFamilyExists,
                'countAfterExpiry' => $countAfterExpiry,
                'purgeFamilyExists' => $purgeFamilyExists,
                'countAfterPurge' => $countAfterPurge,
                'expiredAtSaveExists' => $expiredAtSaveExists,
            ];
        });

        self::assertNull($result['missing']);
        self::assertNull($result['emptyHash']);
        self::assertNull($result['emptyToken']);
        self::assertInstanceOf(RefreshToken::class, $result['found']);
        $found = $result['found'];
        self::assertSame($firstHash, $found->tokenHash);
        self::assertSame('web-app', $found->clientId);
        self::assertSame('user-1', $found->userId);
        self::assertSame(['openid', 'profile'], $found->scopes->toArray());
        self::assertSame(1500, $found->expiresAt);
        self::assertSame(1000, $found->createdAt);
        self::assertSame($familyId, $found->familyId);
        self::assertNull($found->parentTokenHash);
        self::assertFalse($found->isRevoked());
        self::assertTrue($result['revokedFirst']->isRevoked());
        self::assertInstanceOf(RefreshToken::class, $result['foundSecond']);
        self::assertFalse($result['foundSecond']->isRevoked());
        self::assertSame($firstHash, $result['foundSecond']->parentTokenHash);
        self::assertSame($familyId, $result['foundSecond']->familyId);
        self::assertSame(2, $result['familyMembers']);
        self::assertTrue($result['firstAfterFamilyRevoke']->isRevoked());
        self::assertTrue($result['secondAfterFamilyRevoke']->isRevoked());
        self::assertSame(0, $result['familyExistsAfterRevoke']);
        self::assertNull($result['deleted']);
        self::assertSame(0, $result['deleteFamilyExists']);
        self::assertNull($result['expired']);
        self::assertSame(0, $result['expiringFamilyExists']);
        self::assertSame(0, $result['countAfterExpiry']);
        self::assertSame(0, $result['purgeFamilyExists']);
        self::assertSame(0, $result['countAfterPurge']);
        self::assertSame(0, $result['expiredAtSaveExists']);
    }

    #[Test]
    public function redisTtlExpiresCodesAndTokens(): void
    {
        $client = $this->createClient();
        $prefix = $this->prefix();
        $codeStore = new RedisAuthorizationCodeStore($client, $prefix);
        $accessStore = new RedisAccessTokenStore($client, $prefix);
        $refreshStore = new RedisRefreshTokenStore($client, $prefix);

        $result = $this->runInCoroutine(function () use ($client, $prefix, $codeStore, $accessStore, $refreshStore): array {
            $expiresAt = time() + 2;
            $code = new AuthorizationCode(
                codeHash: TokenGenerator::hash('ttl-code'),
                clientId: 'web-app',
                userId: 'user-1',
                redirectUri: 'https://client.example/callback',
                scopes: new ScopeSet(),
                expiresAt: $expiresAt,
                createdAt: time(),
            );
            $access = new AccessToken(
                tokenHash: TokenGenerator::hash('ttl-access'),
                clientId: 'web-app',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: $expiresAt,
                createdAt: time(),
                familyId: 'ttl-family',
            );
            $refresh = new RefreshToken(
                tokenHash: TokenGenerator::hash('ttl-refresh'),
                clientId: 'web-app',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: $expiresAt,
                createdAt: time(),
                familyId: 'ttl-family',
            );
            $codeStore->save($code);
            $accessStore->save($access);
            $refreshStore->save($refresh);
            $ttls = [
                $client->ttl($prefix . 'code:' . $code->codeHash),
                $client->ttl($prefix . 'access:' . $access->tokenHash),
                $client->ttl($prefix . 'refresh:' . $refresh->tokenHash),
            ];
            $before = [
                $client->exists($prefix . 'code:' . $code->codeHash),
                $client->exists($prefix . 'access:' . $access->tokenHash),
                $client->exists($prefix . 'refresh:' . $refresh->tokenHash),
            ];
            delay(2.2);
            $afterExpiry = [
                $client->exists($prefix . 'code:' . $code->codeHash),
                $client->exists($prefix . 'access:' . $access->tokenHash),
                $client->exists($prefix . 'refresh:' . $refresh->tokenHash),
            ];
            $foundAfterExpiry = [
                $codeStore->find($code->codeHash),
                $accessStore->findByHash($access->tokenHash),
                $refreshStore->findByHash($refresh->tokenHash),
            ];
            $codeStore->purge();
            $accessStore->purge();
            $refreshStore->purge();
            $familiesAfterPurge = [
                $client->exists($prefix . 'access_family:ttl-family'),
                $client->exists($prefix . 'refresh_family:ttl-family'),
            ];

            return [
                'ttls' => $ttls,
                'before' => $before,
                'afterExpiry' => $afterExpiry,
                'foundAfterExpiry' => $foundAfterExpiry,
                'familiesAfterPurge' => $familiesAfterPurge,
            ];
        });

        foreach ($result['ttls'] as $ttl) {
            self::assertGreaterThan(0, $ttl);
            self::assertLessThanOrEqual(2, $ttl);
        }

        self::assertSame([1, 1, 1], $result['before']);
        self::assertSame([0, 0, 0], $result['afterExpiry']);
        self::assertSame([null, null, null], $result['foundAfterExpiry']);
        self::assertSame([0, 0], $result['familiesAfterPurge']);
    }

    #[Test]
    public function storesHandleCorruptionEmptyValuesAndRedisFailures(): void
    {
        $client = $this->createClient();
        $prefix = $this->prefix();
        $codeStore = new RedisAuthorizationCodeStore($client, $prefix);
        $accessStore = new RedisAccessTokenStore($client, $prefix);
        $refreshStore = new RedisRefreshTokenStore($client, $prefix);

        $prefixes = [
            static fn (): RedisClientStore => new RedisClientStore($client, ''),
            static fn (): RedisAuthorizationCodeStore => new RedisAuthorizationCodeStore($client, ''),
            static fn (): RedisAccessTokenStore => new RedisAccessTokenStore($client, ''),
            static fn (): RedisRefreshTokenStore => new RedisRefreshTokenStore($client, ''),
        ];

        foreach ($prefixes as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $result = $this->runInCoroutine(function () use ($client, $prefix, $codeStore, $accessStore, $refreshStore): array {
            $codeStore->delete('');
            $accessStore->deleteByHash('');
            $accessStore->revokeByToken('');
            $refreshStore->deleteByHash('');
            $refreshStore->revokeByToken('');
            $empties = [
                $codeStore->find(''),
                $codeStore->consume(''),
                $accessStore->findByHash(''),
                $accessStore->findByToken(''),
                $refreshStore->findByHash(''),
                $refreshStore->findByToken(''),
            ];
            $corruptCodeHash = 'corrupt-code';
            $client->hset($prefix . 'code:' . $corruptCodeHash, [
                'data' => 'not-json',
                'used' => '0',
                'expiresAt' => (string) (time() + 100),
            ]);
            $corruptCode = $codeStore->find($corruptCodeHash);
            $corruptCodeExists = $client->exists($prefix . 'code:' . $corruptCodeHash);
            $client->hset($prefix . 'access:corrupt-access', [
                'data' => '{"tokenHash":123}',
                'revoked' => '0',
                'expiresAt' => (string) (time() + 100),
                'familyId' => '',
            ]);
            $corruptAccess = $accessStore->findByHash('corrupt-access');
            $corruptAccessExists = $client->exists($prefix . 'access:corrupt-access');
            $client->hset($prefix . 'refresh:corrupt-refresh', [
                'data' => 'not-json',
                'revoked' => '0',
                'expiresAt' => (string) (time() + 100),
                'familyId' => 'family',
            ]);
            $corruptRefresh = $refreshStore->findByHash('corrupt-refresh');
            $corruptRefreshExists = $client->exists($prefix . 'refresh:corrupt-refresh');

            return [
                'empties' => $empties,
                'corruptCode' => $corruptCode,
                'corruptCodeExists' => $corruptCodeExists,
                'corruptAccess' => $corruptAccess,
                'corruptAccessExists' => $corruptAccessExists,
                'corruptRefresh' => $corruptRefresh,
                'corruptRefreshExists' => $corruptRefreshExists,
            ];
        });

        self::assertSame([null, null, null, null, null, null], $result['empties']);
        self::assertNull($result['corruptCode']);
        self::assertSame(0, $result['corruptCodeExists']);
        self::assertNull($result['corruptAccess']);
        self::assertSame(0, $result['corruptAccessExists']);
        self::assertNull($result['corruptRefresh']);
        self::assertSame(0, $result['corruptRefreshExists']);

        $this->runInCoroutine(function () use ($client, $prefix): void {
            $client->set($prefix . 'access:wrong-type', 'string');
        });

        try {
            $this->runInCoroutine(function () use ($accessStore): void {
                $accessStore->findByHash('wrong-type');
            });
            self::fail('Expected StoreException');
        } catch (StoreException) {
            self::addToAssertionCount(1);
        }

        $unavailable = new RedisClient(
            new RedisOptions(host: '127.0.0.1', port: 1, connectTimeout: 0.2, commandTimeout: 0.2),
            null,
            $this->loop,
        );
        $failingStore = new RedisClientStore($unavailable, $prefix);

        try {
            $this->runInCoroutine(function () use ($failingStore): void {
                $failingStore->find('any');
            }, 2.0);
            self::fail('Expected StoreException');
        } catch (StoreException) {
            self::addToAssertionCount(1);
        } finally {
            $unavailable->close();
        }

        try {
            $accessStore->findByHash('wrong-type');
            self::fail('Expected StoreException outside coroutine');
        } catch (StoreException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function authorizationCodeConsumeIsAtomicAcrossConcurrentConsumers(): void
    {
        $client = $this->createClient(null, new RedisPoolOptions(maxConnections: 16));
        $now = 1000;
        $store = new RedisAuthorizationCodeStore($client, $this->prefix(), static function () use (&$now): int {
            return $now;
        });
        $code = new AuthorizationCode(
            codeHash: TokenGenerator::hash('concurrent-code'),
            clientId: 'web-app',
            userId: 'user-1',
            redirectUri: 'https://client.example/callback',
            scopes: new ScopeSet(),
            expiresAt: 2000,
            createdAt: 1000,
        );

        $result = $this->runInCoroutine(function () use ($store, $code): array {
            $store->save($code);
            $futures = [];

            for ($index = 0; $index < 12; $index++) {
                $futures[] = async(static fn (): ?AuthorizationCode => $store->consume($code->codeHash));
            }

            $consumed = 0;
            $rejected = 0;

            foreach ($futures as $future) {
                $value = await($future);

                if ($value !== null) {
                    $consumed++;
                } else {
                    $rejected++;
                }
            }

            return [$consumed, $rejected];
        });

        self::assertSame(1, $result[0]);
        self::assertSame(11, $result[1]);
    }

    #[Test]
    public function refreshTokenConsumeMarksTokenRevokedExactlyOnceAndRejectsExpired(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new RedisRefreshTokenStore($client, $this->prefix(), $clock);
        $raw = 'raw-refresh-consume';
        $hash = TokenGenerator::hash($raw);
        $token = new RefreshToken(
            tokenHash: $hash,
            clientId: 'web-app',
            userId: 'user-1',
            scopes: ScopeSet::fromString('openid profile'),
            expiresAt: 2000,
            createdAt: 1000,
            familyId: $hash,
        );
        $expiringRaw = 'raw-refresh-expiring-consume';
        $expiringHash = TokenGenerator::hash($expiringRaw);
        $expiring = new RefreshToken(
            tokenHash: $expiringHash,
            clientId: 'web-app',
            userId: 'user-2',
            scopes: new ScopeSet(),
            expiresAt: 1200,
            createdAt: 1000,
            familyId: $expiringHash,
        );

        $result = $this->runInCoroutine(function () use ($store, $client, $token, $expiring, &$now): array {
            $empty = $store->consumeByHash('');
            $missing = $store->consumeByHash('missing');
            $store->save($token);
            $consumed = $store->consumeByHash($token->tokenHash);
            $consumedAgain = $store->consumeByHash($token->tokenHash);
            $foundAfter = $store->findByHash($token->tokenHash);

            $store->save($expiring);
            $now = 1200;
            $expired = $store->consumeByHash($expiring->tokenHash);
            $expiredExists = $client->exists($this->prefix() . 'refresh:' . $expiring->tokenHash);
            $expiredFamilyExists = $client->exists($this->prefix() . 'refresh_family:' . $expiring->familyId);

            return [
                'empty' => $empty,
                'missing' => $missing,
                'consumed' => $consumed,
                'consumedAgain' => $consumedAgain,
                'foundAfter' => $foundAfter,
                'expired' => $expired,
                'expiredExists' => $expiredExists,
                'expiredFamilyExists' => $expiredFamilyExists,
            ];
        });

        self::assertNull($result['empty']);
        self::assertNull($result['missing']);
        self::assertInstanceOf(RefreshToken::class, $result['consumed']);
        self::assertTrue($result['consumed']->isRevoked());
        self::assertSame($hash, $result['consumed']->tokenHash);
        self::assertNull($result['consumedAgain']);
        self::assertInstanceOf(RefreshToken::class, $result['foundAfter']);
        self::assertTrue($result['foundAfter']->isRevoked());
        self::assertNull($result['expired']);
        self::assertSame(0, $result['expiredExists']);
        self::assertSame(0, $result['expiredFamilyExists']);
    }

    #[Test]
    public function refreshTokenConsumeIsAtomicAcrossConcurrentConsumers(): void
    {
        $client = $this->createClient(null, new RedisPoolOptions(maxConnections: 16));
        $now = 1000;
        $store = new RedisRefreshTokenStore($client, $this->prefix(), static function () use (&$now): int {
            return $now;
        });
        $hash = TokenGenerator::hash('concurrent-refresh');
        $token = new RefreshToken(
            tokenHash: $hash,
            clientId: 'web-app',
            userId: 'user-1',
            scopes: new ScopeSet(),
            expiresAt: 2000,
            createdAt: 1000,
            familyId: $hash,
        );

        $result = $this->runInCoroutine(function () use ($store, $token): array {
            $store->save($token);
            $futures = [];

            for ($index = 0; $index < 12; $index++) {
                $futures[] = async(static fn (): ?RefreshToken => $store->consumeByHash($token->tokenHash));
            }

            $consumed = 0;
            $rejected = 0;

            foreach ($futures as $future) {
                $value = await($future);

                if ($value !== null) {
                    self::assertTrue($value->isRevoked());
                    $consumed++;
                } else {
                    $rejected++;
                }
            }

            return [$consumed, $rejected];
        });

        self::assertSame(1, $result[0]);
        self::assertSame(11, $result[1]);
    }

    #[Test]
    public function purgeRemovesCorruptedWrongTypeExpiredAndOrphanFamilyEntries(): void
    {
        $client = $this->createClient();
        $prefix = $this->prefix();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $codeStore = new RedisAuthorizationCodeStore($client, $prefix, $clock);
        $accessStore = new RedisAccessTokenStore($client, $prefix, $clock);
        $refreshStore = new RedisRefreshTokenStore($client, $prefix, $clock);

        $result = $this->runInCoroutine(function () use ($client, $prefix, $codeStore, $accessStore, $refreshStore, $now): array {
            $codeStore->save(new AuthorizationCode(
                codeHash: TokenGenerator::hash('valid-code'),
                clientId: 'web-app',
                userId: 'user-1',
                redirectUri: 'https://client.example/callback',
                scopes: new ScopeSet(),
                expiresAt: $now + 100,
                createdAt: $now,
            ));
            $client->hset($prefix . 'code:corrupt-code', [
                'data' => 'not-json',
                'expiresAt' => (string) ($now + 100),
            ]);
            $client->set($prefix . 'code:wrong-type', 'value');

            $accessStore->save(new AccessToken(
                tokenHash: TokenGenerator::hash('valid-access'),
                clientId: 'web-app',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: $now + 100,
                createdAt: $now,
                familyId: 'family-keep',
            ));
            $client->hset($prefix . 'access:corrupt', [
                'data' => 'not-json',
                'revoked' => '0',
                'expiresAt' => (string) ($now + 100),
                'familyId' => 'family-corrupt',
            ]);
            $client->set($prefix . 'access:wrong-type', 'value');
            $client->command('SADD', $prefix . 'access_family:family-orphan', 'missing');
            $client->command('SADD', $prefix . 'access_family:family-corrupt', 'corrupt', 'missing');
            $client->command('SADD', $prefix . 'refresh_family:family-orphan', 'missing');

            $refreshStore->save(new RefreshToken(
                tokenHash: TokenGenerator::hash('valid-refresh'),
                clientId: 'web-app',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: $now + 100,
                createdAt: $now,
                familyId: 'family-keep',
            ));
            $client->hset($prefix . 'refresh:corrupt', [
                'data' => 'not-json',
                'revoked' => '0',
                'expiresAt' => (string) ($now + 100),
                'familyId' => 'family-corrupt',
            ]);
            $client->command('SADD', $prefix . 'refresh_family:family-corrupt', 'corrupt', 'missing');

            $codeStore->purge();
            $accessStore->purge();
            $refreshStore->purge();

            return [
                'validCode' => $codeStore->find(TokenGenerator::hash('valid-code')) !== null,
                'corruptCode' => $client->exists($prefix . 'code:corrupt-code'),
                'wrongTypeCode' => $client->exists($prefix . 'code:wrong-type'),
                'validAccess' => $accessStore->findByHash(TokenGenerator::hash('valid-access')) !== null,
                'corruptAccess' => $client->exists($prefix . 'access:corrupt'),
                'wrongTypeAccess' => $client->exists($prefix . 'access:wrong-type'),
                'orphanAccessFamily' => $client->exists($prefix . 'access_family:family-orphan'),
                'corruptAccessFamily' => $client->exists($prefix . 'access_family:family-corrupt'),
                'keptAccessFamily' => $client->command('SCARD', $prefix . 'access_family:family-keep'),
                'validRefresh' => $refreshStore->findByHash(TokenGenerator::hash('valid-refresh')) !== null,
                'corruptRefresh' => $client->exists($prefix . 'refresh:corrupt'),
                'orphanRefreshFamily' => $client->exists($prefix . 'refresh_family:family-orphan'),
                'corruptRefreshFamily' => $client->exists($prefix . 'refresh_family:family-corrupt'),
                'keptRefreshFamily' => $client->command('SCARD', $prefix . 'refresh_family:family-keep'),
            ];
        });

        self::assertTrue($result['validCode']);
        self::assertSame(0, $result['corruptCode']);
        self::assertSame(0, $result['wrongTypeCode']);
        self::assertTrue($result['validAccess']);
        self::assertSame(0, $result['corruptAccess']);
        self::assertSame(0, $result['wrongTypeAccess']);
        self::assertSame(0, $result['orphanAccessFamily']);
        self::assertSame(0, $result['corruptAccessFamily']);
        self::assertSame(1, $result['keptAccessFamily']);
        self::assertTrue($result['validRefresh']);
        self::assertSame(0, $result['corruptRefresh']);
        self::assertSame(0, $result['orphanRefreshFamily']);
        self::assertSame(0, $result['corruptRefreshFamily']);
        self::assertSame(1, $result['keptRefreshFamily']);
    }

    #[Test]
    public function clientStoreDecodedCacheInvalidatesOnExternalOverwriteAndRemoval(): void
    {
        $client = $this->createClient();
        $prefix = $this->prefix();
        $firstStore = new RedisClientStore($client, $prefix);
        $secondStore = new RedisClientStore($client, $prefix);
        $first = Client::public('cached-client', ['https://first.example/callback'], ['read'], ['authorization_code'], 'First');
        $second = Client::public('cached-client', ['https://second.example/callback'], ['write'], ['authorization_code'], 'Second');

        $result = $this->runInCoroutine(function () use ($firstStore, $secondStore, $first, $second): array {
            $firstStore->save($first);
            $loaded = $firstStore->find('cached-client');
            $secondStore->save($second);
            $updated = $firstStore->find('cached-client');
            $firstStore->remove('cached-client');
            $removed = $firstStore->find('cached-client');

            return [$loaded?->name, $updated?->name, $removed];
        });

        self::assertSame('First', $result[0]);
        self::assertSame('Second', $result[1]);
        self::assertNull($result[2]);
    }

    #[Test]
    public function refreshTokenStoreRejectsDescendantsAfterFamilyRevoke(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisRefreshTokenStore($client, $this->prefix(), static function () use (&$now): int {
            return $now;
        });
        $oldHash = TokenGenerator::hash('redis-family-old');

        $result = $this->runInCoroutine(function () use ($store, $oldHash): array {
            $store->save(new RefreshToken(
                tokenHash: $oldHash,
                clientId: 'web-app',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'redis-family',
            ));
            $consumed = $store->consumeByHash($oldHash);
            $successorHash = TokenGenerator::hash('redis-family-successor');
            $store->save(new RefreshToken(
                tokenHash: $successorHash,
                clientId: 'web-app',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'redis-family',
                parentTokenHash: $oldHash,
            ));
            $successorRevokedBefore = $store->findByHash($successorHash)?->isRevoked();
            $store->revokeFamily('redis-family');
            $blocked = false;
            $descendantHash = TokenGenerator::hash('redis-family-descendant');

            try {
                $store->save(new RefreshToken(
                    tokenHash: $descendantHash,
                    clientId: 'web-app',
                    userId: 'user-1',
                    scopes: new ScopeSet(),
                    expiresAt: 2000,
                    createdAt: 1001,
                    familyId: 'redis-family',
                    parentTokenHash: $successorHash,
                ));
            } catch (FamilyRevokedException) {
                $blocked = true;
            }

            $store->revokeFamily('redis-empty-family');
            $emptyBlocked = false;

            try {
                $store->save(new RefreshToken(
                    tokenHash: TokenGenerator::hash('redis-empty-descendant'),
                    clientId: 'web-app',
                    userId: null,
                    scopes: new ScopeSet(),
                    expiresAt: 2000,
                    createdAt: 1001,
                    familyId: 'redis-empty-family',
                ));
            } catch (FamilyRevokedException) {
                $emptyBlocked = true;
            }

            $otherHash = TokenGenerator::hash('redis-active-family');
            $store->save(new RefreshToken(
                tokenHash: $otherHash,
                clientId: 'web-app',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1001,
                familyId: 'redis-active-family',
            ));

            return [
                'consumed' => $consumed !== null,
                'successorRevokedBefore' => $successorRevokedBefore,
                'blocked' => $blocked,
                'descendant' => $store->findByHash($descendantHash),
                'emptyBlocked' => $emptyBlocked,
                'otherRevoked' => $store->findByHash($otherHash)?->isRevoked(),
            ];
        });

        self::assertTrue($result['consumed']);
        self::assertFalse($result['successorRevokedBefore']);
        self::assertTrue($result['blocked']);
        self::assertNull($result['descendant']);
        self::assertTrue($result['emptyBlocked']);
        self::assertFalse($result['otherRevoked']);
    }

    #[Test]
    public function accessTokenStoreRejectsDescendantsAfterFamilyRevoke(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisAccessTokenStore($client, $this->prefix(), static function () use (&$now): int {
            return $now;
        });

        $result = $this->runInCoroutine(function () use ($store): array {
            $store->revokeFamily('redis-access-family');
            $blocked = false;
            $descendantHash = TokenGenerator::hash('redis-access-descendant');

            try {
                $store->save(new AccessToken(
                    tokenHash: $descendantHash,
                    clientId: 'web-app',
                    userId: 'user-1',
                    scopes: new ScopeSet(),
                    expiresAt: 2000,
                    createdAt: 1000,
                    familyId: 'redis-access-family',
                ));
            } catch (FamilyRevokedException) {
                $blocked = true;
            }

            $other = new AccessToken(
                tokenHash: TokenGenerator::hash('redis-access-other'),
                clientId: 'web-app',
                userId: 'user-1',
                scopes: new ScopeSet(),
                expiresAt: 2000,
                createdAt: 1000,
                familyId: 'redis-access-active',
            );
            $store->save($other);

            return [
                'blocked' => $blocked,
                'descendant' => $store->findByHash($descendantHash),
                'otherRevoked' => $store->findByHash($other->tokenHash)?->isRevoked(),
            ];
        });

        self::assertTrue($result['blocked']);
        self::assertNull($result['descendant']);
        self::assertFalse($result['otherRevoked']);
    }
}
