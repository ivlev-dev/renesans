<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\ServerRequest;
use Renesans\OAuth2\Server\Device\DeviceAuthorizationService;
use Renesans\OAuth2\Server\Device\InMemoryDeviceUserCodeRateLimiter;
use Renesans\OAuth2\Server\Endpoint\DeviceAuthorizationEndpoint;
use Renesans\OAuth2\Server\Endpoint\DeviceVerificationEndpoint;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\DeviceAuthorization;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryDeviceCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;

final class DeviceAuthorizationFlowTest extends OAuthTestCase
{
    /**
     * @return array{0: OAuth2Server, 1: InMemoryDeviceCodeStore, 2: ServerOptions}
     */
    private function deviceServer(bool $requireDeviceGrant = true): array
    {
        $options = new ServerOptions(
            issuer: 'https://auth.example.com',
            clock: $this->clock(),
            deviceVerificationUri: 'https://auth.example.com/device',
            deviceCodeTtl: 600,
            devicePollingInterval: 5,
            allowedScopes: ['openid', 'profile', 'read'],
        );
        $clients = new InMemoryClientStore();
        $grants = $requireDeviceGrant
            ? ['authorization_code', 'refresh_token', DeviceAuthorization::GRANT_TYPE]
            : ['authorization_code', 'refresh_token'];
        $clients->addClient(Client::confidential(
            'device-app',
            'device-secret',
            ['https://client.example/callback'],
            ['openid', 'profile', 'read'],
            $grants,
            'Device App',
        ));
        $clients->addClient(Client::public(
            'device-public',
            [],
            ['read'],
            [DeviceAuthorization::GRANT_TYPE],
            'Device Public',
        ));
        $codes = new InMemoryAuthorizationCodeStore($this->clock());
        $accessTokens = new InMemoryAccessTokenStore($this->clock());
        $refreshTokens = new InMemoryRefreshTokenStore($this->clock());
        $deviceCodes = new InMemoryDeviceCodeStore($this->clock());
        $server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $options, null, $deviceCodes);

        return [$server, $deviceCodes, $options];
    }

    #[Test]
    public function deviceAuthorizationEndpointCreatesHashedCodeAndUserFacingResponse(): void
    {
        [$server, $store] = $this->deviceServer();
        $endpoint = $server->deviceAuthorizationEndpoint();
        self::assertInstanceOf(DeviceAuthorizationEndpoint::class, $endpoint);

        $response = $endpoint->handle($this->tokenRequest([
            'scope' => 'openid read',
        ], 'device-app', 'device-secret'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $body = $this->decodeJson($response);
        self::assertIsString($body['device_code']);
        self::assertIsString($body['user_code']);
        self::assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $body['user_code']);
        self::assertSame('https://auth.example.com/device', $body['verification_uri']);
        self::assertStringContainsString('user_code=' . $body['user_code'], $body['verification_uri_complete']);
        self::assertSame(600, $body['expires_in']);
        self::assertSame(5, $body['interval']);
        self::assertSame(1, $store->count());

        $hash = TokenGenerator::hash($body['device_code']);
        $stored = $store->findByDeviceCodeHash($hash);
        self::assertNotNull($stored);
        self::assertSame($body['user_code'], $stored->userCode);
        self::assertSame('device-app', $stored->clientId);
        self::assertSame('openid read', $stored->scopes->toString());
        self::assertSame(DeviceAuthorization::STATUS_PENDING, $stored->status());
        self::assertSame(0, $store->findByUserCode($body['device_code']) === null ? 0 : 1);
        self::assertNull($store->findByDeviceCodeHash($body['device_code']));

        $publicResponse = $endpoint->handle($this->formPost([
            'client_id' => 'device-public',
            'scope' => 'read',
        ]));
        self::assertSame(200, $publicResponse->getStatusCode());
    }

    #[Test]
    public function deviceAuthorizationEndpointValidatesClientScopeAndMethod(): void
    {
        [$server] = $this->deviceServer();
        $endpoint = $server->deviceAuthorizationEndpoint();

        $wrongClient = $endpoint->handle($this->tokenRequest(['scope' => 'read'], 'device-app', 'bad'));
        self::assertSame(401, $wrongClient->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($wrongClient)['error']);

        $badScope = $endpoint->handle($this->tokenRequest(['scope' => 'admin'], 'device-app', 'device-secret'));
        self::assertSame(400, $badScope->getStatusCode());
        self::assertSame('invalid_scope', $this->decodeJson($badScope)['error']);

        $method = $endpoint->handle(new ServerRequest('GET', 'https://auth.example.com/device'));
        self::assertSame(400, $method->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($method)['error']);

        [$noGrantServer] = $this->deviceServer(false);
        $unauthorized = $noGrantServer->deviceAuthorizationEndpoint()->handle($this->tokenRequest(
            ['scope' => 'read'],
            'device-app',
            'device-secret',
        ));
        self::assertSame(400, $unauthorized->getStatusCode());
        self::assertSame('unauthorized_client', $this->decodeJson($unauthorized)['error']);
    }

    #[Test]
    public function fullDeviceFlowHandlesPendingSlowDownApprovalAndRefresh(): void
    {
        [$server] = $this->deviceServer();
        $deviceEndpoint = $server->deviceAuthorizationEndpoint();
        $verification = $server->deviceVerificationEndpoint(new InMemoryDeviceUserCodeRateLimiter(10, 900, $this->clock()), static fn (): bool => true);
        $tokenEndpoint = $server->tokenEndpoint();
        self::assertInstanceOf(DeviceVerificationEndpoint::class, $verification);
        self::assertInstanceOf(TokenEndpoint::class, $tokenEndpoint);

        $created = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'openid read',
        ], 'device-app', 'device-secret')));
        $deviceCode = $created['device_code'];
        $userCode = $created['user_code'];
        self::assertIsString($deviceCode);
        self::assertIsString($userCode);

        $poll = fn (): array => $this->decodeJson($tokenEndpoint->handle($this->tokenRequest([
            'grant_type' => DeviceAuthorization::GRANT_TYPE,
            'device_code' => $deviceCode,
        ], 'device-app', 'device-secret')));

        $pending = $poll();
        self::assertSame('authorization_pending', $pending['error']);

        $slow = $poll();
        self::assertSame('slow_down', $slow['error']);
        $stored = $server->deviceCodes()->findByDeviceCodeHash(TokenGenerator::hash($deviceCode));
        self::assertNotNull($stored);
        self::assertSame(10, $stored->interval());

        $this->now += 10;
        $pendingAgain = $poll();
        self::assertSame('authorization_pending', $pendingAgain['error']);

        $lookup = $verification->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/device?user_code=' . rawurlencode(strtolower(str_replace('-', ' ', $userCode))),
        ));
        self::assertSame(200, $lookup->getStatusCode());
        $lookupBody = $this->decodeJson($lookup);
        self::assertSame('device-app', $lookupBody['client_id']);
        self::assertSame('pending', $lookupBody['status']);
        self::assertArrayNotHasKey('user_code', $lookupBody);

        $approve = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query([
                'user_code' => $userCode,
                'action' => 'approve',
            ]),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(200, $approve->getStatusCode());
        self::assertSame('approved', $this->decodeJson($approve)['status']);

        $tokenResponse = $tokenEndpoint->handle($this->tokenRequest([
            'grant_type' => DeviceAuthorization::GRANT_TYPE,
            'device_code' => $deviceCode,
        ], 'device-app', 'device-secret'));
        self::assertSame(200, $tokenResponse->getStatusCode());
        $tokens = $this->decodeJson($tokenResponse);
        self::assertIsString($tokens['access_token']);
        self::assertSame('Bearer', $tokens['token_type']);
        self::assertIsString($tokens['refresh_token']);
        self::assertSame('openid read', $tokens['scope']);

        $access = $server->accessTokens()->findByToken($tokens['access_token']);
        self::assertNotNull($access);
        self::assertSame('user-1', $access->userId);
        self::assertSame('device-app', $access->clientId);
        $refresh = $server->refreshTokens()->findByToken($tokens['refresh_token']);
        self::assertNotNull($refresh);
        self::assertSame('user-1', $refresh->userId);

        $replay = $tokenEndpoint->handle($this->tokenRequest([
            'grant_type' => DeviceAuthorization::GRANT_TYPE,
            'device_code' => $deviceCode,
        ], 'device-app', 'device-secret'));
        self::assertSame(400, $replay->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($replay)['error']);

        $refreshResponse = $tokenEndpoint->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
        ], 'device-app', 'device-secret'));
        self::assertSame(200, $refreshResponse->getStatusCode());
        $refreshed = $this->decodeJson($refreshResponse);
        self::assertNotSame($tokens['access_token'], $refreshed['access_token']);
    }

    #[Test]
    public function deviceFlowReportsDeniedExpiredClientMismatchAndUnknownCodes(): void
    {
        [$server] = $this->deviceServer();
        $deviceEndpoint = $server->deviceAuthorizationEndpoint();
        $verification = $server->deviceVerificationEndpoint(new InMemoryDeviceUserCodeRateLimiter(10, 900, $this->clock()), static fn (): bool => true);
        $tokenEndpoint = $server->tokenEndpoint();

        $created = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $deviceCode = $created['device_code'];
        $userCode = $created['user_code'];
        self::assertIsString($deviceCode);
        self::assertIsString($userCode);

        $deny = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['user_code' => $userCode, 'action' => 'deny']),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(200, $deny->getStatusCode());
        self::assertSame('denied', $this->decodeJson($deny)['status']);

        $denied = $tokenEndpoint->handle($this->tokenRequest([
            'grant_type' => DeviceAuthorization::GRANT_TYPE,
            'device_code' => $deviceCode,
        ], 'device-app', 'device-secret'));
        self::assertSame(400, $denied->getStatusCode());
        self::assertSame('access_denied', $this->decodeJson($denied)['error']);

        $second = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $secondCode = $second['device_code'];
        self::assertIsString($secondCode);

        $wrongClient = $tokenEndpoint->handle($this->formPost([
            'grant_type' => DeviceAuthorization::GRANT_TYPE,
            'device_code' => $secondCode,
            'client_id' => 'device-public',
        ]));
        self::assertSame(400, $wrongClient->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($wrongClient)['error']);

        $this->now += 601;
        $expired = $tokenEndpoint->handle($this->tokenRequest([
            'grant_type' => DeviceAuthorization::GRANT_TYPE,
            'device_code' => $secondCode,
        ], 'device-app', 'device-secret'));
        self::assertSame(400, $expired->getStatusCode());
        self::assertSame('expired_token', $this->decodeJson($expired)['error']);

        $unknown = $tokenEndpoint->handle($this->tokenRequest([
            'grant_type' => DeviceAuthorization::GRANT_TYPE,
            'device_code' => 'does-not-exist',
        ], 'device-app', 'device-secret'));
        self::assertSame(400, $unknown->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($unknown)['error']);
    }

    #[Test]
    public function verificationEndpointNormalizesCodesAndAppliesRateLimitHook(): void
    {
        [$server] = $this->deviceServer();
        $deviceEndpoint = $server->deviceAuthorizationEndpoint();
        $created = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $userCode = $created['user_code'];
        self::assertIsString($userCode);

        $limiter = new InMemoryDeviceUserCodeRateLimiter(2, 900, $this->clock());
        $verification = $server->deviceVerificationEndpoint($limiter, static fn (): bool => true);
        $request = fn (): ServerRequest => new ServerRequest(
            'POST',
            'https://auth.example.com/device',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['user_code' => 'ZZZZ-ZZZZ', 'action' => 'approve', 'user_id' => 'user-1']),
        );

        $first = $verification->handle($request());
        self::assertSame(400, $first->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($first)['error']);
        $second = $verification->handle($request());
        self::assertSame(400, $second->getStatusCode());
        $third = $verification->handle($request());
        self::assertSame(429, $third->getStatusCode());
        self::assertSame('Too many verification attempts', $this->decodeJson($third)['error_description']);

        $normalized = DeviceAuthorizationService::normalizeUserCode(' ' . strtolower(substr($userCode, 0, 4)) . ' ' . substr($userCode, 5) . ' ');
        self::assertSame($userCode, $normalized);
        self::assertNull(DeviceAuthorizationService::normalizeUserCode('short'));
        self::assertNull(DeviceAuthorizationService::normalizeUserCode('OOOO-OOOO'));
    }

    #[Test]
    public function verificationEndpointRequiresTrustedUserAttributeAndIgnoresBodyUserId(): void
    {
        [$server] = $this->deviceServer();
        $deviceEndpoint = $server->deviceAuthorizationEndpoint();
        $limiter = new InMemoryDeviceUserCodeRateLimiter(10, 900, $this->clock());
        $verification = $server->deviceVerificationEndpoint($limiter, static fn (): bool => true);

        $created = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $userCode = $created['user_code'];
        self::assertIsString($userCode);

        $lookup = $verification->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/device?user_code=' . rawurlencode($userCode),
        ));
        self::assertSame(200, $lookup->getStatusCode());
        $lookupBody = $this->decodeJson($lookup);
        self::assertSame('device-app', $lookupBody['client_id']);
        self::assertSame('read', $lookupBody['scope']);
        self::assertSame('pending', $lookupBody['status']);
        self::assertArrayNotHasKey('user_code', $lookupBody);

        $spoofed = $verification->handle(new ServerRequest(
            'POST',
            'https://auth.example.com/device',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query([
                'user_code' => $userCode,
                'action' => 'approve',
                'user_id' => 'attacker',
            ]),
        ));
        self::assertSame(401, $spoofed->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($spoofed)['error']);
        $stored = $server->deviceCodes()->findByUserCode($userCode);
        self::assertNotNull($stored);
        self::assertSame(DeviceAuthorization::STATUS_PENDING, $stored->status());
        self::assertNull($stored->userId());

        $approved = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['user_code' => $userCode, 'action' => 'approve']),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(200, $approved->getStatusCode());
        self::assertSame('approved', $this->decodeJson($approved)['status']);
        $stored = $server->deviceCodes()->findByUserCode($userCode);
        self::assertNotNull($stored);
        self::assertSame('user-1', $stored->userId());

        $second = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $secondCode = $second['user_code'];
        self::assertIsString($secondCode);
        $approvedByLegacyAttribute = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['user_code' => $secondCode, 'action' => 'approve']),
        ))->withAttribute('user_id', 'user-2'));
        self::assertSame(200, $approvedByLegacyAttribute->getStatusCode());
        $storedSecond = $server->deviceCodes()->findByUserCode($secondCode);
        self::assertNotNull($storedSecond);
        self::assertSame('user-2', $storedSecond->userId());
    }

    #[Test]
    public function verificationEndpointUsesSafeDefaultRateLimiter(): void
    {
        [$server] = $this->deviceServer();
        $deviceEndpoint = $server->deviceAuthorizationEndpoint();
        $verification = $server->deviceVerificationEndpoint(null, static fn (): bool => true);
        $created = $this->decodeJson($deviceEndpoint->handle($this->tokenRequest([
            'scope' => 'read',
        ], 'device-app', 'device-secret')));
        $userCode = $created['user_code'];
        self::assertIsString($userCode);

        $approve = $verification->handle((new ServerRequest(
            'POST',
            'https://auth.example.com/device',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['user_code' => $userCode, 'action' => 'approve']),
        ))->withAttribute('userId', 'user-1'));
        self::assertSame(200, $approve->getStatusCode());
        self::assertSame('approved', $this->decodeJson($approve)['status']);

        $lookup = $verification->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/device?user_code=' . rawurlencode($userCode),
        ));
        self::assertSame(200, $lookup->getStatusCode());
        self::assertSame('approved', $this->decodeJson($lookup)['status']);

        $stored = $server->deviceCodes()->findByUserCode($userCode);
        self::assertNotNull($stored);
        self::assertSame(DeviceAuthorization::STATUS_APPROVED, $stored->status());
        self::assertSame('user-1', $stored->userId());
    }

    #[Test]
    public function userCodeNormalizationCoversFastAndFallbackPaths(): void
    {
        self::assertSame('BCDF-GHJK', DeviceAuthorizationService::normalizeUserCode('BCDF-GHJK'));
        self::assertSame('BCDF-GHJK', DeviceAuthorizationService::normalizeUserCode('bcdf-ghjk'));
        self::assertSame('BCDF-GHJK', DeviceAuthorizationService::normalizeUserCode('BCDFGHJK'));
        self::assertSame('BCDF-GHJK', DeviceAuthorizationService::normalizeUserCode(" bcdf\tghjk "));
        self::assertSame('BCDF-GHJK', DeviceAuthorizationService::normalizeUserCode('B-C-D-F G-H-J-K'));
        self::assertNull(DeviceAuthorizationService::normalizeUserCode(''));
        self::assertNull(DeviceAuthorizationService::normalizeUserCode('BCDF-GHJ'));
        self::assertNull(DeviceAuthorizationService::normalizeUserCode('BCDF-GHJ1'));
        self::assertNull(DeviceAuthorizationService::normalizeUserCode('BCDF-GHJO'));

        [$server] = $this->deviceServer();
        $endpoint = $server->deviceAuthorizationEndpoint();

        for ($i = 0; $i < 8; $i++) {
            $response = $this->decodeJson($endpoint->handle($this->tokenRequest([
                'scope' => 'read',
            ], 'device-app', 'device-secret')));
            self::assertIsString($response['user_code']);
            self::assertMatchesRegularExpression('/^[BCDFGHJKLMNPQRSTVWXZ23456789]{4}-[BCDFGHJKLMNPQRSTVWXZ23456789]{4}$/', $response['user_code']);
            self::assertSame($response['user_code'], DeviceAuthorizationService::normalizeUserCode(strtolower($response['user_code'])));
        }
    }
}
