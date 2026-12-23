<?php

declare(strict_types=1);

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\AuthorizationState;
use Renesans\OAuth2\Client\InMemoryAuthorizationStateStore;
use Renesans\OAuth2\Client\InMemoryTokenStore;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\OAuth2ClientOptions;
use Renesans\OAuth2\Client\OAuth2Token;
use Renesans\OAuth2\Client\Pkce as ClientPkce;
use Renesans\OAuth2\Server\Endpoint\IntrospectionEndpoint;
use Renesans\OAuth2\Server\Endpoint\RevocationEndpoint;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Middleware\BearerTokenMiddleware;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\Security\ClientAuthenticator;
use Renesans\OAuth2\Server\Security\Pkce;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Token\TokenService;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\IdTokenValidator;
use Renesans\Oidc\Client\InMemoryDiscoveryCache;
use Renesans\Oidc\Client\JwksFetcher;
use Renesans\Oidc\Client\OidcClaims;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Client\OidcOptions;
use Renesans\Oidc\Client\OidcToken;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Provider\DiscoveryHandler;
use Renesans\Oidc\Provider\IdTokenIssuer;
use Renesans\Oidc\Provider\InMemoryUserInfoProvider;
use Renesans\Oidc\Provider\JwkExporter;
use Renesans\Oidc\Provider\JwksHandler;
use Renesans\Oidc\Provider\OidcProviderOptions;
use Renesans\Oidc\Provider\UserInfoHandler;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

final class BenchFakeHttpClient implements ClientInterface
{
    /**
     * @var Closure(RequestInterface): ResponseInterface
     */
    private Closure $handler;

    public function __construct(Closure $handler)
    {
        $this->handler = $handler;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return ($this->handler)($request);
    }
}

final class BenchPassHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/plain'], 'ok');
    }
}

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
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

$now = 1_700_000_000;
$clock = static function () use (&$now): int {
    return $now;
};

$json = static function (array $data, int $status = 200): Response {
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
};

$basicHeader = static fn (string $id, string $secret): string => 'Basic ' . base64_encode(urlencode($id) . ':' . urlencode($secret));

$scopes = ScopeSet::fromArray(['openid', 'profile']);
$serverOptions = new ServerOptions(
    issuer: 'https://auth.example.com',
    clock: $clock,
    allowedScopes: ['openid', 'profile', 'email', 'read', 'write', 'admin'],
);
$clients = new InMemoryClientStore();
$clients->addClient(Client::confidential(
    'web-app',
    'app-secret',
    ['https://client.example/callback'],
    ['openid', 'profile', 'email'],
    ['authorization_code', 'refresh_token'],
    'Web App',
));
$clients->addClient(Client::confidential(
    'service',
    'service-secret',
    [],
    ['read', 'write'],
    ['client_credentials'],
    'Service',
));
$codes = new InMemoryAuthorizationCodeStore($clock);
$accessTokens = new InMemoryAccessTokenStore($clock);
$refreshTokens = new InMemoryRefreshTokenStore($clock);
$server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $serverOptions);
$tokenEndpoint = $server->tokenEndpoint();
$tokenService = $server->tokenService();

$opaqueIssued = $tokenService->issueAccessToken('web-app', 'user-1', $scopes);
$opaqueToken = $opaqueIssued->value;
$bearerMiddleware = new BearerTokenMiddleware($accessTokens, $serverOptions, ['openid']);
$passHandler = new BenchPassHandler();
$bearerRequest = new ServerRequest('GET', 'https://api.example.com/resource', [
    'Authorization' => 'Bearer ' . $opaqueToken,
]);

$runBench('oauth2_server_bearer_middleware_opaque', 'oauth2-server', 'BearerTokenMiddleware with valid opaque access token', static function () use ($bearerMiddleware, $bearerRequest, $passHandler): void {
    $bearerMiddleware->process($bearerRequest, $passHandler);
});

$verifier = str_repeat('v', 64);
$challenge = Pkce::challengeFromVerifier($verifier);
$basicWeb = $basicHeader('web-app', 'app-secret');
$authCodeHeaders = ['Authorization' => $basicWeb, 'Content-Type' => 'application/x-www-form-urlencoded'];

$runBench('oauth2_server_token_exchange_authorization_code', 'oauth2-server', 'TokenEndpoint authorization_code POST with PKCE, form parsing and Basic auth', static function () use ($codes, $now, $scopes, $challenge, $tokenEndpoint, $authCodeHeaders): void {
    $rawCode = TokenGenerator::generateCode();
    $codes->save(new AuthorizationCode(
        codeHash: TokenGenerator::hash($rawCode),
        clientId: 'web-app',
        userId: 'user-1',
        redirectUri: 'https://client.example/callback',
        scopes: $scopes,
        expiresAt: $now + 600,
        codeChallenge: $challenge,
        codeChallengeMethod: 'S256',
        createdAt: $now,
    ));
    $body = http_build_query([
        'grant_type' => 'authorization_code',
        'code' => $rawCode,
        'redirect_uri' => 'https://client.example/callback',
        'code_verifier' => str_repeat('v', 64),
    ]);
    $tokenEndpoint->handle(new ServerRequest('POST', 'https://auth.example.com/token', $authCodeHeaders, $body));
});

$refreshValue = $tokenService->issueRefreshToken('web-app', 'user-1', $scopes)->value;
$refreshHeaders = $authCodeHeaders;

$runBench('oauth2_server_refresh_rotation', 'oauth2-server', 'TokenEndpoint refresh_token grant with rotation and reuse tracking', static function () use (&$refreshValue, $tokenEndpoint, $refreshHeaders): void {
    $body = http_build_query([
        'grant_type' => 'refresh_token',
        'refresh_token' => $refreshValue,
    ]);
    $response = $tokenEndpoint->handle(new ServerRequest('POST', 'https://auth.example.com/token', $refreshHeaders, $body));
    $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    $refreshValue = $decoded['refresh_token'];
});

$serviceHeaders = ['Authorization' => $basicHeader('service', 'service-secret'), 'Content-Type' => 'application/x-www-form-urlencoded'];

$runBench('oauth2_server_client_credentials', 'oauth2-server', 'TokenEndpoint client_credentials grant with scope parsing', static function () use ($tokenEndpoint, $serviceHeaders): void {
    $body = http_build_query([
        'grant_type' => 'client_credentials',
        'scope' => 'read write',
    ]);
    $tokenEndpoint->handle(new ServerRequest('POST', 'https://auth.example.com/token', $serviceHeaders, $body));
});

$introspection = new IntrospectionEndpoint($clients, $accessTokens, $refreshTokens, $serverOptions);

$runBench('oauth2_server_introspection', 'oauth2-server', 'IntrospectionEndpoint POST with active opaque access token', static function () use ($introspection, $opaqueToken, $authCodeHeaders): void {
    $body = http_build_query([
        'token' => $opaqueToken,
        'token_type_hint' => 'access_token',
    ]);
    $introspection->handle(new ServerRequest('POST', 'https://auth.example.com/introspect', $authCodeHeaders, $body));
});

$revocation = new RevocationEndpoint($clients, $accessTokens, $refreshTokens, $serverOptions);

$runBench('oauth2_server_revocation', 'oauth2-server', 'RevocationEndpoint POST with access token', static function () use ($revocation, $opaqueToken, $authCodeHeaders): void {
    $body = http_build_query([
        'token' => $opaqueToken,
        'token_type_hint' => 'access_token',
    ]);
    $revocation->handle(new ServerRequest('POST', 'https://auth.example.com/revoke', $authCodeHeaders, $body));
});

$jwtManager = new JwtManager(new HmacKey('jwt-bench-secret-0123456789abcdef'), new JwtOptions(clock: $clock, issuer: 'https://auth.example.com'));
$jwtOptions = new ServerOptions(
    issuer: 'https://auth.example.com',
    clock: $clock,
    jwtManager: $jwtManager,
    jwtAlgorithm: 'HS256',
    accessTokenTtl: 300,
);
$jwtAccessTokens = new InMemoryAccessTokenStore($clock);
$jwtTokenService = new TokenService($jwtAccessTokens, new InMemoryRefreshTokenStore($clock), $jwtOptions);
$jwtToken = $jwtTokenService->issueAccessToken('web-app', 'user-1', $scopes)->value;

$runBench('oauth2_server_jwt_access_token_validate', 'oauth2-server', 'TokenService resolveAccessToken validating HS256 JWT and store lookup', static function () use ($jwtTokenService, $jwtToken): void {
    $jwtTokenService->resolveAccessToken($jwtToken);
});

$runBench('oauth2_server_pkce_verify', 'oauth2-server', 'Pkce::verify S256 verifier and challenge', static function () use ($verifier, $challenge): void {
    Pkce::verify($verifier, $challenge, Pkce::METHOD_S256);
});

$authenticator = new ClientAuthenticator($clients);
$authBasicRequest = new ServerRequest('POST', 'https://auth.example.com/token', [
    'Authorization' => $basicWeb,
    'Content-Type' => 'application/x-www-form-urlencoded',
]);

$runBench('oauth2_server_client_authenticator', 'oauth2-server', 'ClientAuthenticator Basic auth header parsing and secret check', static function () use ($authenticator, $authBasicRequest): void {
    $authenticator->authenticate($authBasicRequest, ['grant_type' => 'authorization_code']);
});

$clientOptions = new OAuth2ClientOptions(
    clientId: 'web-app',
    clientSecret: 'app-secret',
    redirectUri: 'https://client.example/callback',
    authorizationEndpoint: 'https://idp.example.com/authorize',
    tokenEndpoint: 'https://idp.example.com/token',
    revocationEndpoint: 'https://idp.example.com/revoke',
    introspectionEndpoint: 'https://idp.example.com/introspect',
    scopes: ['openid', 'profile'],
    clock: $clock,
);
$tokenJson = json_encode([
    'access_token' => 'fresh-access-token',
    'token_type' => 'Bearer',
    'refresh_token' => 'fresh-refresh-token',
    'expires_in' => 3600,
    'scope' => 'openid profile',
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$clientHttp = new BenchFakeHttpClient(static function (RequestInterface $request) use ($json, $tokenJson): ResponseInterface {
    $uri = (string) $request->getUri();

    if (str_ends_with($uri, '/token')) {
        return new Response(200, ['Content-Type' => 'application/json'], $tokenJson);
    }

    if (str_ends_with($uri, '/userinfo')) {
        return $json(['sub' => 'user-1', 'name' => 'Alice', 'email' => 'alice@example.com']);
    }

    return $json(['ok' => true]);
});
$clientTokenStore = new InMemoryTokenStore();
$oauth2Client = new OAuth2Client($clientOptions, $clientHttp, tokenStore: $clientTokenStore);
$clientStateStore = $oauth2Client->getStateStore();

$runBench('oauth2_client_create_authorization_url', 'oauth2-client', 'OAuth2Client createAuthorizationUrl with PKCE S256 and state storage', static function () use ($oauth2Client): void {
    $oauth2Client->createAuthorizationUrl();
});

$runBench('oauth2_client_exchange_authorization_code', 'oauth2-client', 'OAuth2Client exchangeAuthorizationCode via fake PSR-18 response', static function () use ($oauth2Client, $clientStateStore, $now): void {
    $clientStateStore->save(new AuthorizationState(
        'state-exchange',
        str_repeat('v', 64),
        'https://client.example/callback',
        ['openid', 'profile'],
        null,
        $now,
        $now + 600,
    ));
    $oauth2Client->exchangeAuthorizationCode('auth-code-1', 'state-exchange');
});

$refreshToken = new OAuth2Token('old-access', 'Bearer', 'old-refresh', $now + 3600, ['openid', 'profile']);

$runBench('oauth2_client_refresh_token', 'oauth2-client', 'OAuth2Client refreshToken via fake PSR-18 and token store', static function () use ($oauth2Client, $refreshToken): void {
    $oauth2Client->refreshToken($refreshToken);
});

$validToken = new OAuth2Token('valid-access-token', 'Bearer', 'refresh', $now + 3600, ['openid', 'profile']);
$expiredToken = new OAuth2Token('expired-access-token', 'Bearer', 'refresh', $now - 1, ['openid', 'profile']);
$apiRequest = new Request('GET', 'https://api.example.com/resource');

$runBench('oauth2_client_send_authorized_request_valid', 'oauth2-client', 'OAuth2Client sendAuthorizedRequest with valid token and fake PSR-18', static function () use ($oauth2Client, $apiRequest, $validToken): void {
    $oauth2Client->sendAuthorizedRequest($apiRequest, $validToken);
});

$runBench('oauth2_client_send_authorized_request_expired', 'oauth2-client', 'OAuth2Client sendAuthorizedRequest refreshing expired token before request', static function () use ($oauth2Client, $apiRequest, $expiredToken): void {
    $oauth2Client->sendAuthorizedRequest($apiRequest, $expiredToken);
});

$runBench('oauth2_client_pkce_generate_challenge', 'oauth2-client', 'Pkce generateVerifier + challengeS256', static function (): void {
    $generated = ClientPkce::generateVerifier();
    ClientPkce::challengeS256($generated);
});

$clientStateStoreForBench = new InMemoryAuthorizationStateStore();
$clientTokenStoreForBench = new InMemoryTokenStore();

$runBench('oauth2_client_inmemory_stores', 'oauth2-client', 'InMemory state save/consume and token save/get', static function () use ($clientStateStoreForBench, $clientTokenStoreForBench, $now): void {
    $clientStateStoreForBench->save(new AuthorizationState('state-1', 'verifier', 'https://client.example/callback', ['openid'], null, $now, $now + 600));
    $clientStateStoreForBench->consume('state-1', $now);
    $clientTokenStoreForBench->save(new OAuth2Token('access-token', 'Bearer', 'refresh-token', $now + 3600, ['openid']));
    $clientTokenStoreForBench->get();
});

$rsaResource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if ($rsaResource === false) {
    throw new RuntimeException('Unable to generate RSA benchmark key');
}
$rsaPem = '';
if (!openssl_pkey_export($rsaResource, $rsaPem)) {
    throw new RuntimeException('Unable to export RSA benchmark key');
}
$ecResource = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
if ($ecResource === false) {
    throw new RuntimeException('Unable to generate EC benchmark key');
}
$ecPem = '';
if (!openssl_pkey_export($ecResource, $ecPem)) {
    throw new RuntimeException('Unable to export EC benchmark key');
}
$rsaKey = new RsaKey($rsaPem, 'rsa-1', Algorithm::RS256);
$ecKey = new EcKey($ecPem, 'ec-1', Algorithm::ES256);
$issuer = 'https://op.example.com';
$discoveryData = [
    'issuer' => $issuer,
    'authorization_endpoint' => $issuer . '/authorize',
    'token_endpoint' => $issuer . '/token',
    'jwks_uri' => $issuer . '/.well-known/jwks.json',
    'userinfo_endpoint' => $issuer . '/userinfo',
    'revocation_endpoint' => $issuer . '/revoke',
    'introspection_endpoint' => $issuer . '/introspect',
    'end_session_endpoint' => $issuer . '/logout',
    'response_types_supported' => ['code'],
    'subject_types_supported' => ['public'],
    'id_token_signing_alg_values_supported' => ['RS256', 'ES256'],
    'scopes_supported' => ['openid', 'profile', 'email'],
    'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
    'code_challenge_methods_supported' => ['S256', 'plain'],
    'claims_supported' => ['sub', 'iss', 'aud', 'exp', 'iat', 'name', 'email'],
];
$providerMetadata = ProviderMetadata::fromArray($discoveryData, $issuer);
$rsaJwks = JwkExporter::exportKeys(new KeySet([$rsaKey]));
$ecJwks = JwkExporter::exportKeys(new KeySet([$ecKey]));
$rsaJwksJson = json_encode($rsaJwks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$ecJwksJson = json_encode($ecJwks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$discoveryJson = json_encode($discoveryData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$oidcOptions = new OidcOptions(
    issuer: $issuer,
    clientId: 'client-1',
    clientSecret: 'client-secret',
    redirectUri: 'https://client.example/callback',
    scopes: ['openid', 'profile', 'email'],
    clock: $clock,
);

$discoveryHttp = new BenchFakeHttpClient(static function (RequestInterface $request) use ($discoveryJson, $rsaJwksJson): ResponseInterface {
    if (str_contains((string) $request->getUri(), 'openid-configuration')) {
        return new Response(200, ['Content-Type' => 'application/json'], $discoveryJson);
    }

    return new Response(200, ['Content-Type' => 'application/json'], $rsaJwksJson);
});
$discoveryCache = new InMemoryDiscoveryCache($clock);
$discoveryClient = new DiscoveryClient($discoveryHttp, $discoveryCache, $clock, allowUnsafeRedirectingClient: true);
$discoveryClient->discover($issuer);
$oidcClientDiscovery = new OidcClient($oidcOptions, $discoveryHttp, null, $discoveryClient, allowUnsafeRedirectingClient: true);

$runBench('oidc_client_discovery_from_cache', 'oidc', 'OidcClient getDiscovery served from InMemoryDiscoveryCache', static function () use ($oidcClientDiscovery): void {
    $oidcClientDiscovery->getDiscovery();
});

$runBench('oidc_client_create_authorization_url', 'oidc', 'OidcClient createAuthorizationUrl with generated state, nonce and PKCE', static function () use ($oidcClientDiscovery): void {
    $oidcClientDiscovery->createAuthorizationUrl();
});

$oidcTokenHttp = new BenchFakeHttpClient(static function (RequestInterface $request) use ($json, $discoveryJson, $rsaJwksJson): ResponseInterface {
    $uri = (string) $request->getUri();

    if (str_contains($uri, 'openid-configuration')) {
        return new Response(200, ['Content-Type' => 'application/json'], $discoveryJson);
    }

    if (str_contains($uri, 'jwks')) {
        return new Response(200, ['Content-Type' => 'application/json'], $rsaJwksJson);
    }

    if (str_ends_with($uri, '/token')) {
        return $json([
            'access_token' => 'access-token-1',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'refresh-token-1',
        ]);
    }

    if (str_ends_with($uri, '/userinfo')) {
        return $json(['sub' => 'user-1', 'name' => 'Alice', 'email' => 'alice@example.com']);
    }

    return $json(['error' => 'not_found'], 404);
});

$rsaJwtManager = new JwtManager(new KeySet([$rsaKey]), new JwtOptions(typ: 'JWT', clock: $clock));
$ecJwtManager = new JwtManager(new KeySet([$ecKey]), new JwtOptions(typ: 'JWT', clock: $clock));
$rsaFetcher = new JwksFetcher($oidcTokenHttp, $clock, allowUnsafeRedirectingClient: true);
$ecFetcher = new JwksFetcher(new BenchFakeHttpClient(static fn (): Response => new Response(200, ['Content-Type' => 'application/json'], $ecJwksJson)), $clock, allowUnsafeRedirectingClient: true);
$rsaValidator = new IdTokenValidator($oidcOptions, $rsaFetcher, $clock);
$ecValidator = new IdTokenValidator($oidcOptions, $ecFetcher, $clock);
$rsaClaims = [
    'iss' => $issuer,
    'sub' => 'user-1',
    'aud' => 'client-1',
    'iat' => $now,
    'exp' => $now + 3600,
];
$rsaIdToken = $rsaJwtManager->issue($rsaClaims, algorithm: 'RS256');
$ecIdToken = $ecJwtManager->issue($rsaClaims, algorithm: 'ES256');
$rsaValidator->validate($rsaIdToken, $providerMetadata);
$ecValidator->validate($ecIdToken, $providerMetadata);

$runBench('oidc_client_id_token_validate_rs256', 'oidc', 'IdTokenValidator RS256 validation with cached JWKS', static function () use ($rsaValidator, $rsaIdToken, $providerMetadata): void {
    $rsaValidator->validate($rsaIdToken, $providerMetadata);
});

$runBench('oidc_client_id_token_validate_es256', 'oidc', 'IdTokenValidator ES256 validation with cached JWKS', static function () use ($ecValidator, $ecIdToken, $providerMetadata): void {
    $ecValidator->validate($ecIdToken, $providerMetadata);
});

$injectedDiscovery = new DiscoveryClient($oidcTokenHttp, null, $clock, $providerMetadata, allowUnsafeRedirectingClient: true);
$oidcClient = new OidcClient($oidcOptions, $oidcTokenHttp, null, $injectedDiscovery, allowUnsafeRedirectingClient: true);
$oidcClient->getDiscovery();
$rsaFetcher->getKeys($providerMetadata->jwksUri);
$sourceToken = new OidcToken(
    accessToken: 'old-access-token',
    idToken: $rsaIdToken,
    claims: new OidcClaims($rsaClaims),
    tokenType: 'Bearer',
    refreshToken: 'old-refresh-token',
    expiresAt: $now + 3600,
    scopes: ['openid', 'profile', 'email'],
);
$refreshClaims = [
    'iss' => $issuer,
    'sub' => 'user-1',
    'aud' => 'client-1',
    'iat' => $now,
    'exp' => $now + 3600,
];
$refreshIdToken = $rsaJwtManager->issue($refreshClaims, algorithm: 'RS256');
$oidcRefreshHttp = new BenchFakeHttpClient(static function (RequestInterface $request) use ($json, $rsaJwksJson, $refreshIdToken): ResponseInterface {
    $uri = (string) $request->getUri();

    if (str_contains($uri, 'jwks')) {
        return new Response(200, ['Content-Type' => 'application/json'], $rsaJwksJson);
    }

    if (str_ends_with($uri, '/token')) {
        return $json([
            'access_token' => 'new-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'new-refresh-token',
            'id_token' => $refreshIdToken,
        ]);
    }

    if (str_ends_with($uri, '/userinfo')) {
        return $json(['sub' => 'user-1', 'name' => 'Alice', 'email' => 'alice@example.com']);
    }

    return $json(['error' => 'not_found'], 404);
});
$oidcRefreshClient = new OidcClient(
    $oidcOptions,
    $oidcRefreshHttp,
    null,
    new DiscoveryClient($oidcRefreshHttp, null, $clock, $providerMetadata, allowUnsafeRedirectingClient: true),
    allowUnsafeRedirectingClient: true,
);
$oidcRefreshClient->getDiscovery();
$oidcRefreshFetcher = new JwksFetcher($oidcRefreshHttp, $clock, allowUnsafeRedirectingClient: true);
$oidcRefreshFetcher->getKeys($providerMetadata->jwksUri);

$oidcRefreshClientWithCache = new OidcClient(
    $oidcOptions,
    $oidcRefreshHttp,
    null,
    new DiscoveryClient($oidcRefreshHttp, null, $clock, $providerMetadata, allowUnsafeRedirectingClient: true),
    null,
    $oidcRefreshFetcher,
    allowUnsafeRedirectingClient: true,
);

$runBench('oidc_client_refresh_with_id_token', 'oidc', 'OidcClient refreshToken with new ID token validation via cached JWKS', static function () use ($oidcRefreshClientWithCache, $sourceToken): void {
    $oidcRefreshClientWithCache->refreshToken($sourceToken);
});

$runBench('oidc_client_fetch_user_info', 'oidc', 'OidcClient fetchUserInfo with expected subject check via fake PSR-18', static function () use ($oidcClient): void {
    $oidcClient->fetchUserInfo('access-token-1', 'user-1');
});

$providerKeySet = new KeySet([$rsaKey]);
$providerJwtManager = new JwtManager($providerKeySet, new JwtOptions(typ: 'JWT', clock: $clock));
$userInfoProvider = new InMemoryUserInfoProvider([
    'user-1' => ['name' => 'Alice', 'email' => 'alice@example.com'],
]);
$providerOptions = new OidcProviderOptions(
    issuer: $issuer,
    idTokenManager: $providerJwtManager,
    userInfoProvider: $userInfoProvider,
    jwksKeys: $providerKeySet,
    signingAlgorithm: 'RS256',
    clock: $clock,
);
$idTokenIssuer = new IdTokenIssuer($providerOptions);

$runBench('oidc_provider_id_token_issue', 'oidc', 'IdTokenIssuer issue RS256 ID token with at_hash', static function () use ($idTokenIssuer, $now): void {
    $idTokenIssuer->issue('user-1', 'client-1', ['openid', 'profile'], 'nonce-1', 'access-token-1', $now);
});

$discoveryHandler = new DiscoveryHandler($providerOptions);
$getRequest = new ServerRequest('GET', 'https://op.example.com/.well-known/openid-configuration');

$runBench('oidc_provider_discovery_handler', 'oidc', 'DiscoveryHandler GET metadata JSON response', static function () use ($discoveryHandler, $getRequest): void {
    $discoveryHandler->handle($getRequest);
});

$jwksHandler = new JwksHandler($providerOptions);
$jwksRequest = new ServerRequest('GET', 'https://op.example.com/.well-known/jwks.json');

$runBench('oidc_provider_jwks_handler', 'oidc', 'JwksHandler GET exports public keys and encodes JWKS', static function () use ($jwksHandler, $jwksRequest): void {
    $jwksHandler->handle($jwksRequest);
});

$userInfoHandlerOptions = new ServerOptions(issuer: $issuer, allowedScopes: ['openid', 'profile', 'email'], clock: $clock);
$userInfoAccessTokens = new InMemoryAccessTokenStore($clock);
$userInfoToken = (new TokenService($userInfoAccessTokens, new InMemoryRefreshTokenStore($clock), $userInfoHandlerOptions))
    ->issueAccessToken('client-1', 'user-1', ScopeSet::fromArray(['openid', 'profile', 'email']))->value;
$userInfoHandler = new UserInfoHandler($userInfoAccessTokens, $userInfoHandlerOptions, $userInfoProvider);
$userInfoRequest = new ServerRequest('GET', 'https://op.example.com/userinfo', [
    'Authorization' => 'Bearer ' . $userInfoToken,
]);

$runBench('oidc_provider_user_info_handler', 'oidc', 'UserInfoHandler GET token resolution, claims and JSON response', static function () use ($userInfoHandler, $userInfoRequest): void {
    $userInfoHandler->handle($userInfoRequest);
});
