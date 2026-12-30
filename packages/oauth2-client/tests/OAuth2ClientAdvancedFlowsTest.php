<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use Renesans\Http\Message\Response;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\AuthorizationRequest;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\OAuth2\Client\Exception\AccessDeniedException;
use Renesans\OAuth2\Client\Exception\DeviceAuthorizationPendingException;
use Renesans\OAuth2\Client\Exception\ExpiredTokenException;
use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\Exception\SlowDownException;
use Renesans\OAuth2\Client\Exception\TokenRequestException;
use Renesans\OAuth2\Client\InMemoryTokenStore;
use Renesans\OAuth2\Client\JarmResponse;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\OAuth2ClientOptions;
use Renesans\OAuth2\Client\PushedAuthorizationRequest;
use Renesans\OAuth2\Client\Tests\Support\FakeHttpClient;
use Renesans\OAuth2\Client\Tests\Support\OAuth2ClientTestCase;

final class OAuth2ClientAdvancedFlowsTest extends OAuth2ClientTestCase
{
    private static ?string $ecPem = null;

    private static ?string $rsaPem = null;

    private function ecKey(): EcKey
    {
        $pem = self::$ecPem;
        if ($pem === null) {
            $resource = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'prime256v1',
            ]);
            self::assertNotFalse($resource);
            $pem = '';
            self::assertTrue(openssl_pkey_export($resource, $pem));
            self::$ecPem = $pem;
        }

        return new EcKey($pem);
    }

    private function rsaKey(): RsaKey
    {
        $pem = self::$rsaPem;
        if ($pem === null) {
            $resource = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            self::assertNotFalse($resource);
            $pem = '';
            self::assertTrue(openssl_pkey_export($resource, $pem));
            self::$rsaPem = $pem;
        }

        return new RsaKey($pem, 'rsa-1', Algorithm::RS256);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function advancedOptions(array $overrides = []): OAuth2ClientOptions
    {
        $defaults = [
            'clientId' => 'client-id',
            'clientSecret' => 'client-secret',
            'redirectUri' => 'https://app.example.com/callback',
            'authorizationEndpoint' => 'https://idp.example.com/authorize',
            'tokenEndpoint' => 'https://idp.example.com/token',
            'scopes' => ['openid', 'profile'],
        ];

        return new OAuth2ClientOptions(...array_merge($defaults, $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJwtSegment(string $segment): array
    {
        $decoded = json_decode(Base64Url::decode($segment), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testDpopKeyAttachesProofsAndHandlesBoundTokens(): void
    {
        $http = new FakeHttpClient();
        $options = $this->advancedOptions(['dpopKey' => $this->ecKey()]);
        $tokenStore = new InMemoryTokenStore();
        $client = new OAuth2Client($options, $http, null, $tokenStore);
        $builder = $client->getDpopProofBuilder();
        self::assertNotNull($builder);
        $jkt = $builder->thumbprint();

        $authRequest = $client->createAuthorizationUrl(state: 'state-dpop');
        $params = FakeHttpClient::queryParams($authRequest->url);
        self::assertSame($jkt, $params['dpop_jkt'] ?? null);

        $http->enqueue($this->jsonResponse(200, [
            'access_token' => 'access-1',
            'token_type' => 'DPoP',
            'refresh_token' => 'refresh-1',
            'expires_in' => 3600,
            'scope' => 'openid profile',
        ]));

        $token = $client->exchangeAuthorizationCode('code-1', 'state-dpop');
        self::assertSame('DPoP', $token->tokenType);
        $tokenRequest = $http->lastRequest();
        self::assertStringStartsWith('Basic ', $tokenRequest->getHeaderLine('Authorization'));
        $dpopHeader = $tokenRequest->getHeaderLine('DPoP');
        self::assertNotSame('', $dpopHeader);
        $parts = explode('.', $dpopHeader);
        self::assertCount(3, $parts);
        $header = $this->decodeJwtSegment($parts[0]);
        $claims = $this->decodeJwtSegment($parts[1]);
        self::assertSame('dpop+jwt', $header['typ']);
        self::assertSame('ES256', $header['alg']);
        self::assertSame('POST', $claims['htm']);
        self::assertSame('https://idp.example.com/token', $claims['htu']);
        self::assertIsInt($claims['iat']);

        $http->enqueue(new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'));
        $resourceResponse = $client->sendAuthorizedRequest(new \Renesans\Http\Message\Request('GET', 'https://api.example.com/me?field=1'), $token);
        self::assertSame(200, $resourceResponse->getStatusCode());
        $resourceRequest = $http->lastRequest();
        self::assertSame('DPoP access-1', $resourceRequest->getHeaderLine('Authorization'));
        $resourceProof = $resourceRequest->getHeaderLine('DPoP');
        $resourceParts = explode('.', $resourceProof);
        $resourceClaims = $this->decodeJwtSegment($resourceParts[1]);
        self::assertSame('GET', $resourceClaims['htm']);
        self::assertSame('https://api.example.com/me', $resourceClaims['htu']);
        $digest = hash('sha256', 'access-1', true);
        self::assertSame(Base64Url::encode(substr($digest, 0, 16)), $resourceClaims['ath']);
        self::assertNotSame($claims['jti'], $resourceClaims['jti']);

        $http->enqueue($this->jsonResponse(200, [
            'access_token' => 'access-2',
            'token_type' => 'DPoP',
            'refresh_token' => 'refresh-2',
            'expires_in' => 3600,
        ]));
        $refreshed = $client->refreshToken($token);
        self::assertSame('DPoP', $refreshed->tokenType);
        self::assertNotSame('', $http->lastRequest()->getHeaderLine('DPoP'));
        self::assertSame('refresh-2', $tokenStore->get()?->refreshToken);

        $noKeyClient = new OAuth2Client($this->advancedOptions(), new FakeHttpClient(), null, $tokenStore);
        $this->expectException(InvalidConfigurationException::class);
        $noKeyClient->sendAuthorizedRequest(new \Renesans\Http\Message\Request('GET', 'https://api.example.com/me'), $token);
    }

    public function testDeviceAuthorizationStartPollAndWaitHelpers(): void
    {
        $http = new FakeHttpClient();
        $tokenStore = new InMemoryTokenStore();
        $options = $this->advancedOptions([
            'deviceAuthorizationEndpoint' => 'https://idp.example.com/device',
            'scopes' => ['openid', 'read'],
        ]);
        $client = new OAuth2Client($options, $http, null, $tokenStore);

        $http->enqueue($this->jsonResponse(200, [
            'device_code' => 'device-code-1',
            'user_code' => 'ABCD-EFGH',
            'verification_uri' => 'https://idp.example.com/verify',
            'verification_uri_complete' => 'https://idp.example.com/verify?user_code=ABCD-EFGH',
            'expires_in' => 600,
            'interval' => 5,
        ]));
        $authorization = $client->startDeviceAuthorization(['read']);
        self::assertSame('device-code-1', $authorization->deviceCode);
        self::assertSame('ABCD-EFGH', $authorization->userCode);
        self::assertSame('https://idp.example.com/verify', $authorization->verificationUri);
        self::assertSame('https://idp.example.com/verify?user_code=ABCD-EFGH', $authorization->verificationUriComplete);
        self::assertSame(5, $authorization->interval);
        self::assertSame(600, $authorization->expiresIn);
        self::assertFalse($authorization->isExpired());
        self::assertSame(['scope' => 'read'], FakeHttpClient::formParams($http->lastRequest()));

        $http->enqueue($this->errorResponse(400, 'authorization_pending'));
        try {
            $client->pollDeviceToken($authorization);
            self::fail('Expected pending exception');
        } catch (DeviceAuthorizationPendingException $exception) {
            self::assertInstanceOf(TokenRequestException::class, $exception);
            self::assertSame('authorization_pending', $exception->error);
        }
        self::assertSame([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'device_code' => 'device-code-1',
        ], FakeHttpClient::formParams($http->lastRequest()));

        $http->enqueue($this->errorResponse(400, 'slow_down'));
        try {
            $client->pollDeviceToken('device-code-1');
            self::fail('Expected slow_down exception');
        } catch (SlowDownException $exception) {
            self::assertSame('slow_down', $exception->error);
        }

        $http->enqueue($this->errorResponse(400, 'expired_token'));
        try {
            $client->pollDeviceToken('device-code-1');
            self::fail('Expected expired_token exception');
        } catch (ExpiredTokenException $exception) {
            self::assertSame('expired_token', $exception->error);
        }

        $http->enqueue($this->errorResponse(400, 'access_denied'));
        try {
            $client->pollDeviceToken('device-code-1');
            self::fail('Expected access_denied exception');
        } catch (AccessDeniedException $exception) {
            self::assertSame('access_denied', $exception->error);
        }

        $sleeps = [];
        $http->enqueue($this->errorResponse(400, 'authorization_pending'));
        $http->enqueue($this->jsonResponse(200, [
            'access_token' => 'device-access',
            'token_type' => 'Bearer',
            'refresh_token' => 'device-refresh',
            'expires_in' => 3600,
            'scope' => 'read',
        ]));
        $token = $client->waitForDeviceToken($authorization, static function (int $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });
        self::assertSame('device-access', $token->accessToken);
        self::assertSame([5], $sleeps);
        self::assertSame('device-access', $tokenStore->get()?->accessToken);
    }

    public function testPushedAuthorizationRequestHelpers(): void
    {
        $http = new FakeHttpClient();
        $options = $this->advancedOptions([
            'pushedAuthorizationEndpoint' => 'https://idp.example.com/par',
        ]);
        $client = new OAuth2Client($options, $http);

        $http->enqueue($this->jsonResponse(201, [
            'request_uri' => 'urn:ietf:params:oauth:request_uri:par-1',
            'expires_in' => 90,
        ]));
        $pushed = $client->createPushedAuthorizationRequest(
            scopes: ['openid', 'profile'],
            state: 'state-par',
            nonce: 'nonce-par',
        );
        self::assertInstanceOf(PushedAuthorizationRequest::class, $pushed);
        self::assertSame('urn:ietf:params:oauth:request_uri:par-1', $pushed->requestUri);
        self::assertSame(90, $pushed->expiresIn);
        self::assertFalse($pushed->isExpired());
        self::assertNotNull($pushed->authorizationUrl);
        $urlParams = FakeHttpClient::queryParams((string) $pushed->authorizationUrl);
        self::assertSame('client-id', $urlParams['client_id'] ?? null);
        self::assertSame('urn:ietf:params:oauth:request_uri:par-1', $urlParams['request_uri'] ?? null);

        $parRequest = $http->lastRequest();
        self::assertSame('https://idp.example.com/par', (string) $parRequest->getUri());
        self::assertStringStartsWith('Basic ', $parRequest->getHeaderLine('Authorization'));
        $params = FakeHttpClient::formParams($parRequest);
        self::assertSame('code', $params['response_type']);
        self::assertArrayNotHasKey('client_id', $params);
        self::assertSame('https://app.example.com/callback', $params['redirect_uri']);
        self::assertSame('openid profile', $params['scope']);
        self::assertSame('state-par', $params['state']);
        self::assertSame('nonce-par', $params['nonce']);
        self::assertSame('S256', $params['code_challenge_method']);
        self::assertArrayHasKey('code_challenge', $params);
        self::assertNotNull($client->getStateStore()->consume('state-par'));

        $http->enqueue($this->jsonResponse(201, [
            'request_uri' => 'urn:ietf:params:oauth:request_uri:direct',
            'expires_in' => 60,
        ]));
        $direct = $client->pushAuthorizationRequest([
            'response_type' => 'code',
            'client_id' => 'client-id',
            'redirect_uri' => 'https://app.example.com/callback',
            'scope' => 'openid',
            'state' => 'direct',
        ]);
        self::assertSame('urn:ietf:params:oauth:request_uri:direct', $direct->requestUri);
        self::assertSame(60, $direct->expiresIn);
        self::assertSame('direct', FakeHttpClient::formParams($http->lastRequest())['state'] ?? null);
    }

    public function testJarmResponseVerificationAndExtraction(): void
    {
        $key = $this->rsaKey();
        $manager = new JwtManager(
            new KeySet([$key]),
            new JwtOptions(algorithm: Algorithm::RS256, typ: 'oauth-authz-resp+jwt', clock: fn (): int => 1700000000),
        );
        $now = 1700000000;
        $keys = new KeySet([$key]);
        $jwt = $manager->issue([
            'iss' => 'https://idp.example.com',
            'aud' => 'client-id',
            'iat' => $now,
            'exp' => $now + 300,
            'code' => 'code-1',
            'state' => 'state-1',
        ]);
        $response = JarmResponse::verify($jwt, $keys, 'https://idp.example.com', 'client-id', $now);
        self::assertSame('code-1', $response->code);
        self::assertSame('state-1', $response->state);
        self::assertNull($response->error);
        self::assertSame($jwt, JarmResponse::extractResponseParameter(['response' => $jwt]));

        $errorJwt = $manager->issue([
            'iss' => 'https://idp.example.com',
            'aud' => ['client-id', 'other'],
            'exp' => $now + 300,
            'error' => 'access_denied',
            'error_description' => 'Denied',
            'state' => 'state-err',
        ]);
        $errorResponse = JarmResponse::verify($errorJwt, $keys, 'https://idp.example.com', 'client-id', $now);
        self::assertSame('access_denied', $errorResponse->error);
        self::assertSame('Denied', $errorResponse->errorDescription);
        self::assertSame('state-err', $errorResponse->state);

        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->advancedOptions(['clock' => static fn (): int => 1700000000]), $http);
        $parsed = $client->parseJarmResponse($jwt, $keys, 'https://idp.example.com');
        self::assertSame('code-1', $parsed->code);

        $invalid = [
            $manager->issue(['iss' => 'https://evil.example.com', 'aud' => 'client-id', 'exp' => $now + 300, 'code' => 'code']),
            $manager->issue(['iss' => 'https://idp.example.com', 'aud' => 'other', 'exp' => $now + 300, 'code' => 'code']),
            $manager->issue(['iss' => 'https://idp.example.com', 'aud' => 'client-id', 'exp' => $now - 31, 'code' => 'code']),
            $manager->issue(['iss' => 'https://idp.example.com', 'aud' => 'client-id', 'exp' => $now + 300, 'iat' => $now + 100, 'code' => 'code']),
            $manager->issue(['iss' => 'https://idp.example.com', 'aud' => 'client-id', 'exp' => $now + 300]),
            substr($jwt, 0, -2),
            'not.a.jwt',
        ];

        foreach ($invalid as $candidate) {
            try {
                JarmResponse::verify($candidate, $keys, 'https://idp.example.com', 'client-id', $now);
                self::fail('Invalid JARM response accepted');
            } catch (OAuth2ClientException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            JarmResponse::extractResponseParameter([]);
            self::fail('Missing response parameter accepted');
        } catch (OAuth2ClientException) {
            self::addToAssertionCount(1);
        }

        $noneManager = new JwtManager(new \Renesans\Jwt\Key\HmacKey('jarm-hmac-test-secret-0123456789abcdef'), new JwtOptions(algorithm: Algorithm::HS256, clock: fn (): int => $now));
        $hmacJwt = $noneManager->issue(['iss' => 'https://idp.example.com', 'aud' => 'client-id', 'exp' => $now + 300, 'code' => 'code']);
        try {
            JarmResponse::verify($hmacJwt, $keys, 'https://idp.example.com', 'client-id', $now);
            self::fail('HMAC JARM response accepted');
        } catch (OAuth2ClientException) {
            self::addToAssertionCount(1);
        }
    }

    public function testAuthorizationRequestParametersMatchUrlAndJarmSupportsEc(): void
    {
        $builder = new DpopProofBuilder($this->ecKey());
        $options = $this->advancedOptions(['dpopKey' => $this->ecKey()]);
        $request = AuthorizationRequest::buildAuthorizationUrl(
            $options,
            scopes: ['openid', 'profile'],
            state: 'state-params',
            nonce: 'nonce-params',
            extraParams: ['prompt' => 'consent', 'max_age' => 60],
            dpopJkt: $builder->thumbprint(),
        );
        $query = FakeHttpClient::queryParams($request->url);
        self::assertSame($query, $request->parameters);
        self::assertSame($builder->thumbprint(), $request->parameters['dpop_jkt'] ?? null);

        $key = $this->ecKey();
        $keys = new KeySet([$key]);
        $now = 1_700_000_000;
        $manager = new JwtManager(
            $keys,
            new JwtOptions(algorithm: Algorithm::ES256, typ: 'oauth-authz-resp+jwt', clock: static fn (): int => $now),
        );
        $jwt = $manager->issue([
            'iss' => 'https://idp.example.com',
            'aud' => 'client-id',
            'iat' => $now,
            'exp' => $now + 300,
            'code' => 'ec-code',
            'state' => 'ec-state',
        ], algorithm: 'ES256');
        $verified = JarmResponse::verify($jwt, $keys, 'https://idp.example.com', 'client-id', $now);
        self::assertSame('ec-code', $verified->code);
        self::assertSame('ec-state', $verified->state);

        $tamperedHeader = Base64Url::encode('{"alg":"ES256","typ":"JOSE"}');
        $segments = explode('.', $jwt);
        $tampered = $tamperedHeader . '.' . $segments[1] . '.' . $segments[2];

        try {
            JarmResponse::verify($tampered, $keys, 'https://idp.example.com', 'client-id', $now);
            self::fail('Tampered JARM header accepted');
        } catch (OAuth2ClientException) {
            self::addToAssertionCount(1);
        }
    }
}
