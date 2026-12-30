<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\HmacKey;
use Renesans\OAuth2\Server\Device\DeviceAuthorizationService;
use Renesans\OAuth2\Server\Device\InMemoryDeviceUserCodeRateLimiter;
use Renesans\OAuth2\Server\Endpoint\DeviceAuthorizationEndpoint;
use Renesans\OAuth2\Server\Endpoint\DeviceVerificationEndpoint;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\DeviceAuthorization;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\Security\InMemoryRateLimiter;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryDeviceCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;

final class SecurityHardeningTest extends OAuthTestCase
{
    #[Test]
    public function authorizationCodeReuseRevokesIssuedTokenFamily(): void
    {
        [$server, $clients, $codes, $accessTokens, $refreshTokens, $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $obtained = $this->obtainAuthorizationCode($auth);
        $params = [
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://client.example/callback',
        ];

        $first = $token->handle($this->tokenRequest($params, 'web-app', 'app-secret'));
        self::assertSame(200, $first->getStatusCode());
        $tokens = $this->decodeJson($first);
        $access = $accessTokens->findByToken((string) $tokens['access_token']);
        $refresh = $refreshTokens->findByToken((string) $tokens['refresh_token']);
        self::assertNotNull($access);
        self::assertNotNull($refresh);
        self::assertSame(TokenGenerator::hash($obtained['code']), $access->familyId);
        self::assertSame(TokenGenerator::hash($obtained['code']), $refresh->familyId);
        self::assertTrue($access->isUsable($this->now));

        $replay = $token->handle($this->tokenRequest($params, 'web-app', 'app-secret'));
        self::assertSame(400, $replay->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($replay)['error']);

        self::assertTrue($accessTokens->findByToken((string) $tokens['access_token'])?->isRevoked());
        self::assertTrue($refreshTokens->findByToken((string) $tokens['refresh_token'])?->isRevoked());

        $refreshAfterReuse = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $tokens['refresh_token'],
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $refreshAfterReuse->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($refreshAfterReuse)['error']);
    }

    #[Test]
    public function authorizationCodeReuseRevokesAccessTokenWithoutRefreshGrant(): void
    {
        [$server, $clients, $codes, $accessTokens, , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $obtained = $this->obtainAuthorizationCode($auth, [
            'client_id' => 'encoded client',
            'redirect_uri' => 'https://encoded.example/callback',
            'scope' => 'read',
        ]);
        $params = [
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://encoded.example/callback',
        ];
        $first = $token->handle($this->tokenRequest($params, 'encoded client', 'p@ss word&+'));
        self::assertSame(200, $first->getStatusCode());
        $accessToken = (string) $this->decodeJson($first)['access_token'];
        self::assertTrue($accessTokens->findByToken($accessToken)?->isUsable($this->now));

        $replay = $token->handle($this->tokenRequest($params, 'encoded client', 'p@ss word&+'));
        self::assertSame(400, $replay->getStatusCode());
        self::assertTrue($accessTokens->findByToken($accessToken)->isRevoked());
    }

    #[Test]
    public function revocationOfRefreshTokenRevokesWholeFamilyWithRotationDisabled(): void
    {
        $options = new ServerOptions(
            clock: $this->clock(),
            enableRefreshRotation: false,
            introspectionClients: ['web-app'],
        );
        [$server, $clients, $codes, $accessTokens, $refreshTokens, $options] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $firstTokens = $this->issueTokensViaCodeFlow($token, $auth);
        $firstRefresh = (string) $firstTokens['refresh_token'];

        $rotated = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $firstRefresh,
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $rotated->getStatusCode());
        $siblingBody = $this->decodeJson($rotated);
        $siblingRefresh = (string) $siblingBody['refresh_token'];
        $siblingAccess = (string) $siblingBody['access_token'];
        self::assertNotSame($firstRefresh, $siblingRefresh);
        self::assertNotNull($refreshTokens->findByToken($siblingRefresh)?->isUsable($this->now));

        $revocation = $server->revocationEndpoint();
        $revoked = $revocation->handle($this->tokenRequest([
            'token' => $firstRefresh,
            'token_type_hint' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $revoked->getStatusCode());

        self::assertTrue($refreshTokens->findByToken($firstRefresh)?->isRevoked());
        self::assertTrue($refreshTokens->findByToken($siblingRefresh)->isRevoked());
        self::assertTrue($accessTokens->findByToken($siblingAccess)?->isRevoked());

        $introspection = $server->introspectionEndpoint();
        $check = $introspection->handle($this->tokenRequest([
            'token' => $siblingRefresh,
            'token_type_hint' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(['active' => false], $this->decodeJson($check));
    }

    #[Test]
    public function introspectionDefaultsToOwnTokensOnly(): void
    {
        $options = new ServerOptions(
            clock: $this->clock(),
            introspectionClients: ['web-app', 'service'],
        );
        [$server, $clients, $codes, $accessTokens, $refreshTokens, $options] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $introspection = $server->introspectionEndpoint();

        $foreignAccess = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'service', 'service-secret'));
        self::assertSame(['active' => false], $this->decodeJson($foreignAccess));

        $foreignRefresh = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['refresh_token'],
            'token_type_hint' => 'refresh_token',
        ], 'service', 'service-secret'));
        self::assertSame(['active' => false], $this->decodeJson($foreignRefresh));

        $own = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'web-app', 'app-secret'));
        self::assertTrue($this->decodeJson($own)['active']);
    }

    #[Test]
    public function deviceVerificationUsesDefaultVerificationPathAndSyncsProvider(): void
    {
        $options = new ServerOptions(issuer: 'https://auth.example.com', clock: $this->clock());
        $store = new InMemoryDeviceCodeStore($this->clock());
        $service = new DeviceAuthorizationService($store, $options);
        $client = Client::confidential(
            'device-app',
            'secret',
            [],
            ['read'],
            [DeviceAuthorization::GRANT_TYPE],
        );
        $code = $service->createAuthorization($client, ScopeSet::fromString('read'));

        self::assertSame('https://auth.example.com/device/verify', $code->verificationUri);
        self::assertStringStartsWith('https://auth.example.com/device/verify?user_code=', $code->verificationUriComplete);
    }

    #[Test]
    public function deviceVerificationEnforcesCsrfForCookieSessionsAndCrossOrigin(): void
    {
        [$server] = $this->deviceSecurityServer();
        $deviceEndpoint = $server->deviceAuthorizationEndpoint();
        $verification = $server->deviceVerificationEndpoint(
            new InMemoryDeviceUserCodeRateLimiter(100, 900, $this->clock()),
            null,
            'csrf-test-secret',
        );

        $created = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $userCode = (string) $created['user_code'];

        $lookup = $verification->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/device/verify?user_code=' . rawurlencode($userCode),
        ));
        self::assertSame(200, $lookup->getStatusCode());
        $lookupBody = $this->decodeJson($lookup);
        self::assertIsString($lookupBody['csrf_token'] ?? null);
        $csrfToken = (string) $lookupBody['csrf_token'];

        $missing = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Cookie' => 'session=abc',
            ],
            http_build_query(['user_code' => $userCode, 'action' => 'approve']),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(403, $missing->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($missing)['error']);

        $approved = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Cookie' => 'session=abc',
                'Origin' => 'https://auth.example.com',
            ],
            http_build_query([
                'user_code' => $userCode,
                'action' => 'approve',
                'csrf_token' => $csrfToken,
            ]),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(200, $approved->getStatusCode());
        self::assertSame('approved', $this->decodeJson($approved)['status']);

        $second = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $crossOrigin = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Origin' => 'https://evil.example',
            ],
            http_build_query(['user_code' => $second['user_code'], 'action' => 'deny']),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(403, $crossOrigin->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($crossOrigin)['error']);

        $validatorEndpoint = new DeviceVerificationEndpoint(
            $server->deviceCodes(),
            $server->options(),
            new InMemoryDeviceUserCodeRateLimiter(100, 900, $this->clock()),
            static fn (): bool => false,
            'csrf-test-secret',
        );
        $rejected = $validatorEndpoint->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['user_code' => $second['user_code'], 'action' => 'deny']),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(403, $rejected->getStatusCode());
    }

    #[Test]
    public function deviceVerificationIsFailClosedWithoutConfiguredCsrfAndRequiresOriginForBrowser(): void
    {
        [$server] = $this->deviceSecurityServer();
        $deviceEndpoint = $server->deviceAuthorizationEndpoint();
        $limiter = new InMemoryDeviceUserCodeRateLimiter(100, 900, $this->clock());

        try {
            $server->deviceVerificationEndpoint($limiter);
            self::fail('Expected missing CSRF configuration rejection');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('csrf', strtolower($exception->getMessage()));
        }

        $verification = $server->deviceVerificationEndpoint($limiter, null, 'shared-csrf-secret');
        $secondProcessVerification = $server->deviceVerificationEndpoint($limiter, null, 'shared-csrf-secret');
        $created = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $userCode = (string) $created['user_code'];

        $lookup = $verification->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/device/verify?user_code=' . rawurlencode($userCode),
        ));
        $csrfToken = (string) ($this->decodeJson($lookup)['csrf_token'] ?? '');
        self::assertNotSame('', $csrfToken);

        $cookieNoCsrf = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Cookie' => 'session=abc',
                'Origin' => 'https://auth.example.com',
            ],
            http_build_query(['user_code' => $userCode, 'action' => 'approve']),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(403, $cookieNoCsrf->getStatusCode());

        $cookieNoOrigin = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Cookie' => 'session=abc',
            ],
            http_build_query([
                'user_code' => $userCode,
                'action' => 'approve',
                'csrf_token' => $csrfToken,
            ]),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(403, $cookieNoOrigin->getStatusCode());

        $crossSite = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Cookie' => 'session=abc',
                'Sec-Fetch-Site' => 'cross-site',
                'Origin' => 'https://auth.example.com',
            ],
            http_build_query([
                'user_code' => $userCode,
                'action' => 'approve',
                'csrf_token' => $csrfToken,
            ]),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(403, $crossSite->getStatusCode());

        $nonBrowser = $secondProcessVerification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query([
                'user_code' => $userCode,
                'action' => 'approve',
                'csrf_token' => $csrfToken,
            ]),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(200, $nonBrowser->getStatusCode());
        self::assertSame('approved', $this->decodeJson($nonBrowser)['status']);

        $second = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $trustedEndpoint = $server->deviceVerificationEndpoint(
            $limiter,
            static fn (): bool => true,
        );
        $trusted = $trustedEndpoint->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['user_code' => $second['user_code'], 'action' => 'deny']),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(200, $trusted->getStatusCode());

        $third = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $trustedAttributeEndpoint = $server->deviceVerificationEndpoint($limiter, null, 'shared-csrf-secret');
        $trustedAttribute = $trustedAttributeEndpoint->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['user_code' => $third['user_code'], 'action' => 'deny']),
        ))->withAttribute('userId', 'user-1')->withAttribute('deviceVerificationVerified', true));
        self::assertSame(200, $trustedAttribute->getStatusCode());
    }

    #[Test]
    public function deviceVerificationSupportsExplicitOriginlessBrowserFlagWithCsrf(): void
    {
        [$server] = $this->deviceSecurityServer();
        $deviceEndpoint = $server->deviceAuthorizationEndpoint();
        $limiter = new InMemoryDeviceUserCodeRateLimiter(100, 900, $this->clock());
        $verification = $server->deviceVerificationEndpoint(
            $limiter,
            null,
            'shared-csrf-secret',
            true,
        );
        $created = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $userCode = (string) $created['user_code'];
        $lookup = $verification->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/device/verify?user_code=' . rawurlencode($userCode),
        ));
        $csrfToken = (string) $this->decodeJson($lookup)['csrf_token'];

        $approved = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device/verify',
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Cookie' => 'session=abc',
            ],
            http_build_query([
                'user_code' => $userCode,
                'action' => 'approve',
                'csrf_token' => $csrfToken,
            ]),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(200, $approved->getStatusCode());
    }

    #[Test]
    public function pushedAuthorizationAndDeviceEndpointsAreRateLimited(): void
    {
        [$server, $clients, , , , $options] = $this->createDefaults();
        $limiter = new InMemoryRateLimiter(2, 60, $this->clock());
        $par = $server->pushedAuthorizationEndpoint($limiter);
        $params = [
            'response_type' => 'code',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
        ];

        $firstPar = $par->handle($this->tokenRequest($params, 'web-app', 'app-secret'));
        self::assertSame(201, $firstPar->getStatusCode());
        $secondPar = $par->handle($this->tokenRequest($params, 'web-app', 'app-secret'));
        self::assertSame(201, $secondPar->getStatusCode());
        $limited = $par->handle($this->tokenRequest($params, 'web-app', 'app-secret'));
        self::assertSame(429, $limited->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($limited)['error']);

        $deviceClients = new InMemoryClientStore();
        $deviceClients->addClient(Client::confidential(
            'device-app',
            'device-secret',
            [],
            ['read'],
            [DeviceAuthorization::GRANT_TYPE],
        ));
        $deviceEndpoint = new DeviceAuthorizationEndpoint(
            $deviceClients,
            new InMemoryDeviceCodeStore($this->clock()),
            new ServerOptions(issuer: 'https://auth.example.com', clock: $this->clock()),
            null,
            new InMemoryRateLimiter(2, 60, $this->clock()),
        );
        $firstDevice = $deviceEndpoint->handle($this->tokenRequest(['scope' => 'read'], 'device-app', 'device-secret'));
        self::assertSame(200, $firstDevice->getStatusCode());
        $secondDevice = $deviceEndpoint->handle($this->tokenRequest(['scope' => 'read'], 'device-app', 'device-secret'));
        self::assertSame(200, $secondDevice->getStatusCode());
        $limitedDevice = $deviceEndpoint->handle($this->tokenRequest(['scope' => 'read'], 'device-app', 'device-secret'));
        self::assertSame(429, $limitedDevice->getStatusCode());
    }

    #[Test]
    public function omittedScopeDefaultsToLeastPrivilege(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $response = $auth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'response_type' => 'code',
                'client_id' => 'web-app',
                'redirect_uri' => 'https://client.example/callback',
                'state' => 'no-scope',
            ]),
        ));
        self::assertSame(302, $response->getStatusCode());
        $query = [];
        parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        self::assertIsString($query['code'] ?? null);

        $exchange = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => 'https://client.example/callback',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $exchange->getStatusCode());
        self::assertSame('', $this->decodeJson($exchange)['scope']);

        $configuredOptions = new ServerOptions(clock: $this->clock(), defaultScopes: ['profile']);
        [$configuredServer, $configuredClients, $configuredCodes, , , $configuredOptions] = $this->createDefaults($configuredOptions);
        $configuredAuth = $this->authorizationEndpoint($configuredClients, $configuredCodes, $configuredOptions);
        $configuredToken = $configuredServer->tokenEndpoint();
        $authorized = $configuredAuth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'response_type' => 'code',
                'client_id' => 'web-app',
                'redirect_uri' => 'https://client.example/callback',
                'state' => 'default-scope',
            ]),
        ));
        $configuredQuery = (string) parse_url($authorized->getHeaderLine('Location'), PHP_URL_QUERY);
        parse_str($configuredQuery, $parsed);
        $code = $parsed['code'] ?? null;
        self::assertIsString($code);
        $configuredExchange = $configuredToken->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => 'https://client.example/callback',
        ], 'web-app', 'app-secret'));
        self::assertSame('profile', $this->decodeJson($configuredExchange)['scope']);
    }

    #[Test]
    public function clientSecretPepperIsEnforced(): void
    {
        $options = new ServerOptions(clock: $this->clock(), clientSecretPepper: 'server-pepper');
        $clients = new InMemoryClientStore();
        $clients->addClient(Client::confidential(
            'peppered',
            'super-secret',
            [],
            ['read'],
            ['client_credentials'],
            'Peppered',
            'client_secret_basic',
            false,
            [],
            'server-pepper',
        ));
        $server = new OAuth2Server(
            $clients,
            new InMemoryAuthorizationCodeStore($this->clock()),
            new InMemoryAccessTokenStore($this->clock()),
            new InMemoryRefreshTokenStore($this->clock()),
            $options,
        );
        $endpoint = $server->tokenEndpoint();
        $ok = $endpoint->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
            'scope' => 'read',
        ], 'peppered', 'super-secret'));
        self::assertSame(200, $ok->getStatusCode());

        $wrongServer = new OAuth2Server(
            $clients,
            new InMemoryAuthorizationCodeStore($this->clock()),
            new InMemoryAccessTokenStore($this->clock()),
            new InMemoryRefreshTokenStore($this->clock()),
            new ServerOptions(clock: $this->clock(), clientSecretPepper: 'other-pepper'),
        );
        $rejected = $wrongServer->tokenEndpoint()->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
            'scope' => 'read',
        ], 'peppered', 'super-secret'));
        self::assertSame(401, $rejected->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($rejected)['error']);
    }

    #[Test]
    public function serverMetadataReflectsConfiguredCapabilities(): void
    {
        $options = new ServerOptions(clock: $this->clock(), allowPlainPkce: true);
        $server = new OAuth2Server(
            new InMemoryClientStore(),
            new InMemoryAuthorizationCodeStore($this->clock()),
            new InMemoryAccessTokenStore($this->clock()),
            new InMemoryRefreshTokenStore($this->clock()),
            $options,
        );
        $metadata = $server->metadata(
            'https://auth.example.com',
            'https://auth.example.com/authorize',
            'https://auth.example.com/token',
        )->toArray();
        self::assertSame(['S256', 'plain'], $metadata['code_challenge_methods_supported']);
        self::assertNotContains('jwt', $metadata['response_modes_supported']);
        self::assertNotContains('query.jwt', $metadata['response_modes_supported']);
        self::assertFalse($metadata['request_parameter_supported']);
        self::assertFalse($metadata['request_uri_parameter_supported']);

        $jarmOptions = new ServerOptions(
            clock: $this->clock(),
            authorizationResponseJwtManager: new JwtManager(
                new HmacKey('jarm-bench-secret-0123456789abcdef'),
                new JwtOptions(algorithm: Algorithm::HS256, typ: 'oauth-authz-resp+jwt', clock: $this->clock()),
            ),
            authorizationResponseSigningAlgorithm: 'HS256',
        );
        $jarmServer = new OAuth2Server(
            new InMemoryClientStore(),
            new InMemoryAuthorizationCodeStore($this->clock()),
            new InMemoryAccessTokenStore($this->clock()),
            new InMemoryRefreshTokenStore($this->clock()),
            $jarmOptions,
        );
        $jarmMetadata = $jarmServer->metadata(
            'https://auth.example.com',
            'https://auth.example.com/authorize',
            'https://auth.example.com/token',
            pushedAuthorizationEndpoint: 'https://auth.example.com/par',
            requestParameterSupported: true,
        )->toArray();
        self::assertContains('jwt', $jarmMetadata['response_modes_supported']);
        self::assertSame(['S256'], $jarmMetadata['code_challenge_methods_supported']);
        self::assertSame(['HS256'], $jarmMetadata['authorization_signing_alg_values_supported']);
        self::assertTrue($jarmMetadata['request_parameter_supported']);
        self::assertTrue($jarmMetadata['request_uri_parameter_supported']);
    }

    /**
     * @return array{0: OAuth2Server}
     */
    private function deviceSecurityServer(): array
    {
        $options = new ServerOptions(
            issuer: 'https://auth.example.com',
            clock: $this->clock(),
            allowedScopes: ['read'],
            deviceVerificationUri: 'https://auth.example.com/device/verify',
        );
        $clients = new InMemoryClientStore();
        $clients->addClient(Client::confidential(
            'device-app',
            'device-secret',
            [],
            ['read'],
            [DeviceAuthorization::GRANT_TYPE],
        ));
        $server = new OAuth2Server(
            $clients,
            new InMemoryAuthorizationCodeStore($this->clock()),
            new InMemoryAccessTokenStore($this->clock()),
            new InMemoryRefreshTokenStore($this->clock()),
            $options,
        );

        return [$server];
    }
}
