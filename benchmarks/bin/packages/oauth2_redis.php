<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\KeySet;
use Renesans\OAuth2\Client\AuthorizationState;
use Renesans\OAuth2\Client\OAuth2Token;
use Renesans\OAuth2\Client\RedisAuthorizationStateStore;
use Renesans\OAuth2\Client\RedisTokenStore;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\Redis\RedisAccessTokenStore;
use Renesans\OAuth2\Server\Store\Redis\RedisAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\Redis\RedisClientStore;
use Renesans\OAuth2\Server\Store\Redis\RedisRefreshTokenStore;
use Renesans\Oidc\Client\OidcAuthorizationState;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Client\RedisDiscoveryCache;
use Renesans\Oidc\Client\RedisJwksCache;
use Renesans\Oidc\Client\RedisOidcAuthorizationStateStore;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Time\Duration;

use function Renesans\Coroutine\async;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$redisHost = getenv('REDIS_HOST') ?: 'redis';
$redisPassword = getenv('REDIS_PASSWORD');

if (!is_string($redisPassword) || $redisPassword === '') {
    $emit([
        'benchmark' => 'oauth2_redis',
        'package' => 'oauth2-server',
        'skipped' => true,
        'reason' => 'REDIS_PASSWORD is not configured; Redis requires AUTH (set it in .env)',
        'notes' => 'oauth2/oidc Redis benchmark',
    ]);
    exit(0);
}

$loop = new EventLoop();
Loop::set($loop);
$prefix = 'renesans:bench:oauth2_redis:' . bin2hex(random_bytes(4)) . ':';
$client = new RedisClient(new RedisOptions(
    host: $redisHost,
    port: (int) (getenv('REDIS_PORT') ?: 6379),
    password: $redisPassword,
    database: (int) (getenv('REDIS_DB') ?: 15),
    clientName: 'renesans-oauth2-redis-bench',
    tls: false,
), null, $loop);

$now = 1_700_000_000;
$clock = static function () use (&$now): int {
    return $now;
};

$future = async(static function () use ($client, $prefix, $clock, $now, $budget, $warmup, $emit): void {
    $runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
        try {
            for ($i = 0; $i < $warmup; $i++) {
                $operation($i);
            }

            $ops = 0;
            $elapsedNs = 0;
            $chunk = 16;
            $index = 0;
            $targetNs = (int) ($budget * 1_000_000_000);

            while ($elapsedNs < $targetNs) {
                $start = hrtime(true);

                for ($i = 0; $i < $chunk; $i++) {
                    $operation($index++);
                }

                $elapsedNs += hrtime(true) - $start;
                $ops += $chunk;
                $chunk = min($chunk * 2, 1024);
            }

            $seconds = $elapsedNs / 1_000_000_000;
            $emit([
                'benchmark' => $name,
                'package' => $package,
                'ops' => $ops,
                'seconds' => $seconds,
                'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
                'rtt_avg_ms' => $seconds > 0.0 ? ($seconds * 1000) / $ops : null,
                'rtt_p99_ms' => null,
                'memory_peak_bytes' => memory_get_peak_usage(true),
                'notes' => $notes,
            ]);
        } catch (Throwable $error) {
            $emit([
                'benchmark' => $name,
                'package' => $package,
                'skipped' => true,
                'reason' => $error::class . ': ' . $error->getMessage(),
                'notes' => $notes,
            ]);
        }
    };

    $prefixes = [
        'client' => $prefix . 'client:',
        'code' => $prefix . 'code:',
        'access' => $prefix . 'access:',
        'refresh' => $prefix . 'refresh:',
        'client_state' => $prefix . 'client_state:',
        'client_token' => $prefix . 'client_token:',
        'oidc_state' => $prefix . 'oidc_state:',
        'discovery' => $prefix . 'discovery:',
        'jwks' => $prefix . 'jwks:',
    ];

    $clientStore = new RedisClientStore($client, $prefixes['client'], $clock);
    $clientModel = Client::confidential(
        'web-app',
        'app-secret',
        ['https://client.example/callback'],
        ['openid', 'profile', 'email'],
        ['authorization_code', 'refresh_token'],
        'Web App',
    );
    $clientStore->save($clientModel);

    $runBench('redis_client_store_save', 'oauth2-server', 'RedisClientStore::save confidential client (SET)', static function () use ($clientStore, $clientModel): void {
        $clientStore->save($clientModel);
    });

    $runBench('redis_client_store_find', 'oauth2-server', 'RedisClientStore::find hit path (GET + decode)', static function () use ($clientStore): void {
        $clientStore->find('web-app');
    });

    $codeStore = new RedisAuthorizationCodeStore($client, $prefixes['code'], $clock);
    $scopes = ScopeSet::fromString('openid profile');
    $code = new AuthorizationCode(
        codeHash: TokenGenerator::hash('bench-code'),
        clientId: 'web-app',
        userId: 'user-1',
        redirectUri: 'https://client.example/callback',
        scopes: $scopes,
        expiresAt: $now + 3600,
        codeChallenge: 'challenge',
        codeChallengeMethod: 'S256',
        nonce: 'nonce-1',
        authTime: $now - 1,
        createdAt: $now,
    );

    $runBench('redis_authorization_code_store_save', 'oauth2-server', 'RedisAuthorizationCodeStore::save (Lua)', static function () use ($codeStore, $code): void {
        $codeStore->save($code);
    });

    $runBench('redis_authorization_code_store_consume', 'oauth2-server', 'RedisAuthorizationCodeStore::save + consume (atomic one-time Lua + decode)', static function () use ($codeStore, $code): void {
        $codeStore->save($code);
        $codeStore->consume($code->codeHash);
    });

    $accessStore = new RedisAccessTokenStore($client, $prefixes['access'], $clock);
    $accessTokens = [];

    for ($index = 0; $index < 128; $index++) {
        $token = new AccessToken(
            tokenHash: TokenGenerator::hash('bench-access-' . $index),
            clientId: 'web-app',
            userId: 'user-1',
            scopes: $scopes,
            expiresAt: $now + 3600,
            createdAt: $now,
            tokenType: 'Bearer',
            jti: 'jti-' . $index,
            familyId: 'bench-family-' . $index,
        );
        $accessTokens[] = $token;
        $accessStore->save($token);
    }

    $runBench('redis_access_token_store_find', 'oauth2-server', 'RedisAccessTokenStore::findByHash hit path (HMGET + decode)', static function (int $index) use ($accessStore, $accessTokens): void {
        $accessStore->findByHash($accessTokens[$index & 127]->tokenHash);
    });

    $revokeAccess = new AccessToken(
        tokenHash: TokenGenerator::hash('bench-access-revoke'),
        clientId: 'web-app',
        userId: 'user-1',
        scopes: $scopes,
        expiresAt: $now + 3600,
        createdAt: $now,
        familyId: 'bench-family-revoke',
    );
    $accessStore->save($revokeAccess);

    $runBench('redis_access_token_store_revoke', 'oauth2-server', 'RedisAccessTokenStore::revokeByHash (Lua HSET revoked)', static function () use ($accessStore, $revokeAccess): void {
        $accessStore->revokeByHash($revokeAccess->tokenHash);
    });

    $familyAccess = new AccessToken(
        tokenHash: TokenGenerator::hash('bench-access-family'),
        clientId: 'web-app',
        userId: 'user-1',
        scopes: $scopes,
        expiresAt: $now + 3600,
        createdAt: $now,
        familyId: 'bench-family-revoke',
    );

    $runBench('redis_access_token_store_revoke_family', 'oauth2-server', 'RedisAccessTokenStore::save + revokeFamily (family index Lua)', static function () use ($accessStore, $familyAccess): void {
        $accessStore->save($familyAccess);
        $accessStore->revokeFamily('bench-family-revoke');
    });

    $refreshStore = new RedisRefreshTokenStore($client, $prefixes['refresh'], $clock);
    $refreshTokens = [];

    for ($index = 0; $index < 128; $index++) {
        $token = new RefreshToken(
            tokenHash: TokenGenerator::hash('bench-refresh-' . $index),
            clientId: 'web-app',
            userId: 'user-1',
            scopes: $scopes,
            expiresAt: $now + 3600,
            createdAt: $now,
            familyId: 'bench-refresh-family-' . $index,
        );
        $refreshTokens[] = $token;
        $refreshStore->save($token);
    }

    $runBench('redis_refresh_token_store_find', 'oauth2-server', 'RedisRefreshTokenStore::findByHash hit path (HMGET + decode)', static function (int $index) use ($refreshStore, $refreshTokens): void {
        $refreshStore->findByHash($refreshTokens[$index & 127]->tokenHash);
    });

    $rotateOldHash = TokenGenerator::hash('bench-refresh-rotate-old');
    $rotateNewHash = TokenGenerator::hash('bench-refresh-rotate-new');
    $rotateFamily = 'bench-refresh-rotate-family';
    $refreshStore->save(new RefreshToken(
        tokenHash: $rotateOldHash,
        clientId: 'web-app',
        userId: 'user-1',
        scopes: $scopes,
        expiresAt: $now + 3600,
        createdAt: $now,
        familyId: $rotateFamily,
    ));
    $rotateNew = new RefreshToken(
        tokenHash: $rotateNewHash,
        clientId: 'web-app',
        userId: 'user-1',
        scopes: $scopes,
        expiresAt: $now + 3600,
        createdAt: $now,
        familyId: $rotateFamily,
        parentTokenHash: $rotateOldHash,
    );

    $runBench('redis_refresh_token_store_rotate', 'oauth2-server', 'RedisRefreshTokenStore::save rotated token + revokeByHash old token', static function () use ($refreshStore, $rotateNew, $rotateOldHash): void {
        $refreshStore->save($rotateNew);
        $refreshStore->revokeByHash($rotateOldHash);
    });

    $familyRefresh = new RefreshToken(
        tokenHash: TokenGenerator::hash('bench-refresh-family'),
        clientId: 'web-app',
        userId: 'user-1',
        scopes: $scopes,
        expiresAt: $now + 3600,
        createdAt: $now,
        familyId: 'bench-refresh-family-revoke',
    );

    $runBench('redis_refresh_token_store_revoke_family', 'oauth2-server', 'RedisRefreshTokenStore::save + revokeFamily (family index Lua)', static function () use ($refreshStore, $familyRefresh): void {
        $refreshStore->save($familyRefresh);
        $refreshStore->revokeFamily('bench-refresh-family-revoke');
    });

    $stateStore = new RedisAuthorizationStateStore($client, $prefixes['client_state'], $clock);
    $authorizationState = new AuthorizationState(
        'bench-state',
        'verifier-1',
        'https://app.example.com/callback',
        ['openid', 'profile'],
        'nonce-1',
        $now,
        $now + 600,
    );

    $runBench('redis_client_state_store_save', 'oauth2-client', 'RedisAuthorizationStateStore::save (SETEX + JSON encode)', static function () use ($stateStore, $authorizationState): void {
        $stateStore->save($authorizationState);
    });

    $runBench('redis_client_state_store_consume', 'oauth2-client', 'RedisAuthorizationStateStore::save + consume (atomic Lua + JSON decode)', static function () use ($stateStore, $authorizationState, $now): void {
        $stateStore->save($authorizationState);
        $stateStore->consume('bench-state', $now + 1);
    });

    $tokenStore = new RedisTokenStore($client, $prefixes['client_token'], $clock);
    $clientToken = new OAuth2Token(
        'access-1',
        'Bearer',
        'refresh-1',
        $now + 3600,
        ['openid', 'profile'],
        ['access_token' => 'access-1', 'expires_in' => 3600, 'nested' => ['a' => 1]],
    );

    $runBench('redis_client_token_store_roundtrip', 'oauth2-client', 'RedisTokenStore::save + get roundtrip (SETEX + JSON)', static function () use ($tokenStore, $clientToken): void {
        $tokenStore->save($clientToken);
        $tokenStore->get();
    });

    $oidcStateStore = new RedisOidcAuthorizationStateStore($client, $prefixes['oidc_state'], $clock);
    $oidcState = new OidcAuthorizationState(
        state: 'bench-oidc-state',
        codeVerifier: 'verifier-1',
        redirectUri: 'https://client.example/callback',
        scopes: ['openid', 'profile'],
        nonce: 'nonce-1',
        createdAt: $now,
        expiresAt: $now + 600,
        maxAge: 120,
    );

    $runBench('redis_oidc_state_store_save', 'oidc', 'RedisOidcAuthorizationStateStore::save (SETEX + JSON encode)', static function () use ($oidcStateStore, $oidcState): void {
        $oidcStateStore->save($oidcState);
    });

    $runBench('redis_oidc_state_store_consume', 'oidc', 'RedisOidcAuthorizationStateStore::save + consume (atomic Lua + JSON decode)', static function () use ($oidcStateStore, $oidcState, $now): void {
        $oidcStateStore->save($oidcState);
        $oidcStateStore->consume('bench-oidc-state', $now + 1);
    });

    $issuer = 'https://op.example.com';
    $metadataPayload = [
        'issuer' => $issuer,
        'authorization_endpoint' => $issuer . '/authorize',
        'token_endpoint' => $issuer . '/token',
        'jwks_uri' => $issuer . '/jwks',
        'userinfo_endpoint' => $issuer . '/userinfo',
        'response_types_supported' => ['code'],
        'subject_types_supported' => ['public'],
        'id_token_signing_alg_values_supported' => ['RS256', 'ES256'],
        'scopes_supported' => ['openid', 'profile', 'email'],
        'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
        'code_challenge_methods_supported' => ['S256', 'plain'],
        'claims_supported' => ['sub', 'iss', 'aud', 'exp', 'iat'],
    ];
    $metadata = ProviderMetadata::fromArray($metadataPayload, $issuer);
    $discoveryCache = new RedisDiscoveryCache($client, $prefixes['discovery'], $clock, 3600);
    $discoveryCache->set($issuer, $metadata);

    $runBench('redis_discovery_cache_get', 'oidc', 'RedisDiscoveryCache::get hit path (GET + decode + ProviderMetadata)', static function () use ($discoveryCache, $issuer): void {
        $discoveryCache->get($issuer);
    });

    $runBench('redis_discovery_cache_set', 'oidc', 'RedisDiscoveryCache::set (toArray + JSON encode + SETEX)', static function () use ($discoveryCache, $issuer, $metadata): void {
        $discoveryCache->set($issuer, $metadata);
    });

    $resource = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'prime256v1',
    ]);

    if ($resource === false) {
        throw new RuntimeException('Unable to create benchmark EC key');
    }

    $pem = '';

    if (!openssl_pkey_export($resource, $pem)) {
        throw new RuntimeException('Unable to export benchmark EC key');
    }

    $keys = new KeySet([new EcKey($pem, 'kid-1', Algorithm::ES256)]);
    $jwksCache = new RedisJwksCache($client, $prefixes['jwks'], $clock, 3600);
    $jwksUri = 'https://op.example.com/jwks';
    $jwksCache->set($jwksUri, $keys);

    $runBench('redis_jwks_cache_get', 'oidc', 'RedisJwksCache::get hit path (GET + decode + JwkSet parse)', static function () use ($jwksCache, $jwksUri): void {
        $jwksCache->get($jwksUri);
    });

    $runBench('redis_jwks_cache_set', 'oidc', 'RedisJwksCache::set (JwkExporter + JSON encode + SETEX)', static function () use ($jwksCache, $jwksUri, $keys): void {
        $jwksCache->set($jwksUri, $keys);
    });

    $runBench('redis_jwks_cache_delete', 'oidc', 'RedisJwksCache::set + delete (SETEX + DEL)', static function () use ($jwksCache, $jwksUri, $keys): void {
        $jwksCache->set($jwksUri, $keys);
        $jwksCache->delete($jwksUri);
    });

    $cursor = '0';

    do {
        $response = $client->command('SCAN', $cursor, 'MATCH', $prefix . '*', 'COUNT', 500);

        if (is_array($response) && isset($response[0], $response[1]) && is_array($response[1])) {
            $cursor = (string) $response[0];
            $keysToDelete = [];

            foreach ($response[1] as $key) {
                if (is_string($key)) {
                    $keysToDelete[] = $key;
                }
            }

            if ($keysToDelete !== []) {
                $client->del(...$keysToDelete);
            }
        } else {
            break;
        }
    } while ($cursor !== '0');
});

try {
    $deadline = hrtime(true) + (int) (60.0 * 1_000_000_000);

    while (!$future->isSettled()) {
        $remaining = $deadline - hrtime(true);

        if ($remaining <= 0) {
            throw new RuntimeException('Redis benchmark timed out');
        }

        $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
    }

    $future->await();
} catch (Throwable $error) {
    $emit([
        'benchmark' => 'oauth2_redis',
        'package' => 'oauth2-server',
        'skipped' => true,
        'reason' => $error::class . ': ' . $error->getMessage(),
        'notes' => 'oauth2/oidc Redis benchmark',
    ]);
} finally {
    try {
        $client->close();
    } catch (Throwable) {
    }

    Loop::reset();
}
