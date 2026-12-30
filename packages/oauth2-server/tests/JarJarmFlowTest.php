<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\JwtValidationOptions;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Support\ServerMetadata;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;

final class JarJarmFlowTest extends OAuthTestCase
{
    private static ?string $clientPem = null;

    private static ?string $serverPem = null;

    private static ?string $otherPem = null;

    private function pem(string $which): string
    {
        $prop = match ($which) {
            'client' => 'clientPem',
            'server' => 'serverPem',
            default => 'otherPem',
        };

        if (self::${$prop} === null) {
            $resource = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            self::assertNotFalse($resource);
            $pem = '';
            self::assertTrue(openssl_pkey_export($resource, $pem));
            self::${$prop} = $pem;
        }

        return self::${$prop};
    }

    private function clientKey(): RsaKey
    {
        return new RsaKey($this->pem('client'), 'client-key', Algorithm::RS256);
    }

    private function serverJwtManager(): JwtManager
    {
        return new JwtManager(
            new KeySet([new RsaKey($this->pem('server'), 'server-key', Algorithm::RS256)]),
            new JwtOptions(algorithm: Algorithm::RS256, typ: 'JWT', clock: $this->clock()),
        );
    }

    /**
     * @return array{0: OAuth2Server, 1: AuthorizationEndpoint, 2: TokenEndpoint}
     */
    private function jarServer(bool $jarm = true, bool $approve = true): array
    {
        $options = new ServerOptions(
            issuer: 'https://auth.example.com',
            clock: $this->clock(),
            allowedScopes: ['openid', 'profile'],
            authorizationResponseJwtManager: $jarm ? $this->serverJwtManager() : null,
            authorizationResponseSigningAlgorithm: 'RS256',
            authorizationResponseTtl: 600,
        );
        $clients = new InMemoryClientStore();
        $clientJwk = (new DpopProofBuilder($this->clientKey(), Algorithm::RS256))->jwk();
        $clientJwk['kid'] = 'client-key';
        $clients->addClient(Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback'],
            ['openid', 'profile'],
            ['authorization_code', 'refresh_token'],
            'Web App',
            'client_secret_basic',
            false,
            [$clientJwk],
        ));
        $clients->addClient(Client::confidential(
            'no-keys',
            'no-keys-secret',
            ['https://nokeys.example/callback'],
            ['openid'],
            ['authorization_code'],
            'No Keys',
        ));
        $codes = new InMemoryAuthorizationCodeStore($this->clock());
        $accessTokens = new InMemoryAccessTokenStore($this->clock());
        $refreshTokens = new InMemoryRefreshTokenStore($this->clock());
        $server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $options);
        $auth = $server->authorizationEndpointWithDecision(
            fn (AuthorizationRequest $request): AuthorizationRequestResult => $approve
                ? AuthorizationRequestResult::approve('user-1')
                : AuthorizationRequestResult::deny('access_denied', 'User denied the request'),
        );

        return [$server, $auth, $server->tokenEndpoint()];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function requestObject(array $overrides = [], ?RsaKey $key = null, ?string $algorithm = null): string
    {
        $key ??= $this->clientKey();
        $now = $this->now;
        $claims = array_merge([
            'iss' => 'web-app',
            'aud' => 'https://auth.example.com/authorize',
            'client_id' => 'web-app',
            'exp' => $now + 300,
            'iat' => $now,
            'jti' => 'jar-jti-' . bin2hex(random_bytes(8)),
            'response_type' => 'code',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
            'state' => 'state-jar',
            'nonce' => 'nonce-jar',
        ], $overrides);

        foreach ($claims as $name => $value) {
            if ($value === null) {
                unset($claims[$name]);
            }
        }

        $alg = $algorithm ?? 'RS256';
        $manager = new JwtManager(
            new KeySet([$key]),
            new JwtOptions(algorithm: Algorithm::from($alg), typ: 'oauth-authz-req+jwt', clock: $this->clock()),
        );

        return $manager->issue($claims, algorithm: $alg);
    }

    /**
     * @param array<string, string> $params
     */
    private function buildAuthorizeRequest(array $params): ServerRequest
    {
        return new ServerRequest('GET', 'https://auth.example.com/authorize?' . http_build_query($params));
    }

    #[Test]
    public function signedRequestObjectIsVerifiedConsumedAndRejectsInvalidClaims(): void
    {
        [, $auth, $token] = $this->jarServer();
        $jwt = $this->requestObject();

        $response = $auth->handle($this->buildAuthorizeRequest(['client_id' => 'web-app', 'request' => $jwt]));
        self::assertSame(302, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        self::assertStringStartsWith('https://client.example/callback?', $location);
        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame('state-jar', $query['state'] ?? null);
        self::assertIsString($query['code'] ?? null);

        $replay = $auth->handle($this->buildAuthorizeRequest(['client_id' => 'web-app', 'request' => $jwt]));
        self::assertSame(400, $replay->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($replay)['error']);

        $tokenResponse = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => 'https://client.example/callback',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $tokenResponse->getStatusCode());

        $otherKey = new RsaKey($this->pem('other'), 'client-key', Algorithm::RS256);
        $invalidObjects = [
            $this->requestObject([], $otherKey),
            $this->requestObject(['aud' => 'https://evil.example/authorize']),
            $this->requestObject(['iss' => 'other-client']),
            $this->requestObject(['client_id' => 'other-client']),
            $this->requestObject(['exp' => $this->now - 301]),
            $this->requestObject(['exp' => $this->now - 1]),
            $this->requestObject(['exp' => $this->now + 301]),
            $this->requestObject(['jti' => null]),
            $this->requestObject(['nbf' => $this->now + 301]),
            $this->requestObject(['iat' => $this->now + 301]),
            $this->requestObject(['exp' => null]),
            $this->requestObject(['redirect_uri' => null]),
            $this->requestObject(['response_type' => null]),
            $this->requestObject(['request' => 'nested']),
            $this->requestObject(['request_uri' => 'urn:test']),
        ];

        foreach ($invalidObjects as $index => $invalid) {
            $result = $auth->handle($this->buildAuthorizeRequest(['client_id' => 'web-app', 'request' => $invalid]));
            self::assertSame(400, $result->getStatusCode(), 'case ' . $index . ' ' . (string) $result->getBody());
            self::assertSame('invalid_request', $this->decodeJson($result)['error']);
        }

        $hmac = new JwtManager(
            new HmacKey('hmac-request-object-secret-0123456789abcdef', 'client-key'),
            new JwtOptions(algorithm: Algorithm::HS256, typ: 'oauth-authz-req+jwt', clock: $this->clock()),
        )->issue([
            'iss' => 'web-app',
            'aud' => 'https://auth.example.com/authorize',
            'client_id' => 'web-app',
            'exp' => $this->now + 300,
            'iat' => $this->now,
            'jti' => 'hmac-jti',
            'response_type' => 'code',
            'redirect_uri' => 'https://client.example/callback',
        ]);
        $hmacRejected = $auth->handle($this->buildAuthorizeRequest(['client_id' => 'web-app', 'request' => $hmac]));
        self::assertSame(400, $hmacRejected->getStatusCode());

        $mixed = $auth->handle($this->buildAuthorizeRequest([
            'client_id' => 'web-app',
            'request' => $this->requestObject(),
            'request_uri' => 'urn:ietf:params:oauth:request_uri:abc',
        ]));
        self::assertSame(400, $mixed->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($mixed)['error']);

        $mixedParams = $auth->handle($this->buildAuthorizeRequest([
            'client_id' => 'web-app',
            'request' => $this->requestObject(),
            'scope' => 'openid',
        ]));
        self::assertSame(400, $mixedParams->getStatusCode());

        $noKeys = $auth->handle($this->buildAuthorizeRequest(['client_id' => 'no-keys', 'request' => $this->requestObject()]));
        self::assertSame(400, $noKeys->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($noKeys)['error']);
    }

    #[Test]
    public function jarmResponseModesDeliverSignedJwtAndVerifyClaims(): void
    {
        [, $auth, $token] = $this->jarServer();
        $expectedModes = [
            'query.jwt' => 'query',
            'fragment.jwt' => 'fragment',
            'jwt' => 'query',
            'form_post.jwt' => 'form_post',
        ];

        foreach ($expectedModes as $mode => $delivery) {
            $params = [
                'response_type' => 'code',
                'client_id' => 'web-app',
                'redirect_uri' => 'https://client.example/callback',
                'scope' => 'openid',
                'state' => 'state-' . $mode,
                'response_mode' => $mode,
            ];
            $response = $auth->handle($this->buildAuthorizeRequest($params));
            $jwt = null;

            if ($delivery === 'query') {
                self::assertSame(302, $response->getStatusCode());
                $location = $response->getHeaderLine('Location');
                self::assertStringStartsWith('https://client.example/callback?', $location);
                $query = [];
                parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
                self::assertIsString($query['response'] ?? null);
                $jwt = $query['response'];
            } elseif ($delivery === 'fragment') {
                self::assertSame(302, $response->getStatusCode());
                $location = $response->getHeaderLine('Location');
                $fragment = (string) parse_url($location, PHP_URL_FRAGMENT);
                self::assertStringStartsWith('response=', $fragment);
                $jwt = urldecode(substr($fragment, strlen('response=')));
            } else {
                self::assertSame(200, $response->getStatusCode());
                self::assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
                $body = (string) $response->getBody();
                self::assertStringContainsString('action="https://client.example/callback"', $body);
                self::assertSame(1, preg_match('/name="response" value="([^"]+)"/', $body, $matches));
                $captured = $matches[1] ?? '';
                self::assertNotSame('', $captured);
                $jwt = html_entity_decode($captured, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }

            $claims = $this->validateJarm($jwt);
            self::assertSame('https://auth.example.com', $claims['iss']);
            self::assertSame('web-app', $claims['aud']);
            self::assertSame($this->now + 600, $claims['exp']);
            self::assertSame($this->now, $claims['iat']);
            self::assertSame('state-' . $mode, $claims['state']);
            self::assertIsString($claims['code']);

            $tokenResponse = $token->handle($this->tokenRequest([
                'grant_type' => 'authorization_code',
                'code' => $claims['code'],
                'redirect_uri' => 'https://client.example/callback',
            ], 'web-app', 'app-secret'));
            self::assertSame(200, $tokenResponse->getStatusCode());
        }
    }

    #[Test]
    public function jarmErrorsAndPlainResponseModesAreSupported(): void
    {
        [, $denyingAuth] = $this->jarServer(true, false);
        foreach (['query.jwt', 'fragment.jwt', 'jwt', 'form_post.jwt'] as $mode) {
            $response = $denyingAuth->handle($this->buildAuthorizeRequest([
                'response_type' => 'code',
                'client_id' => 'web-app',
                'redirect_uri' => 'https://client.example/callback',
                'scope' => 'openid',
                'state' => 'deny-state',
                'response_mode' => $mode,
            ]));

            $jwt = null;
            if (str_starts_with($mode, 'form_post')) {
                self::assertSame(200, $response->getStatusCode());
                self::assertSame(1, preg_match('/name="response" value="([^"]+)"/', (string) $response->getBody(), $matches));
                $captured = $matches[1] ?? '';
                self::assertNotSame('', $captured);
                $jwt = html_entity_decode($captured, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } else {
                self::assertSame(302, $response->getStatusCode());
                $location = $response->getHeaderLine('Location');
                if ($mode === 'query.jwt' || $mode === 'jwt') {
                    $query = [];
                    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
                    self::assertIsString($query['response'] ?? null);
                    $jwt = $query['response'];
                } else {
                    $fragment = (string) parse_url($location, PHP_URL_FRAGMENT);
                    $jwt = urldecode(substr($fragment, strlen('response=')));
                }
            }

            $claims = $this->validateJarm($jwt);
            self::assertSame('access_denied', $claims['error']);
            self::assertSame('User denied the request', $claims['error_description']);
            self::assertSame('deny-state', $claims['state']);
        }

        [, $auth] = $this->jarServer();
        $fragment = $auth->handle($this->buildAuthorizeRequest([
            'response_type' => 'code',
            'client_id' => 'web-app',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
            'state' => 'frag',
            'response_mode' => 'fragment',
        ]));
        self::assertSame(302, $fragment->getStatusCode());
        self::assertStringContainsString('#code=', $fragment->getHeaderLine('Location'));

        $formPost = $auth->handle($this->buildAuthorizeRequest([
            'response_type' => 'code',
            'client_id' => 'web-app',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
            'state' => 'form',
            'response_mode' => 'form_post',
        ]));
        self::assertSame(200, $formPost->getStatusCode());
        self::assertStringContainsString('name="code"', (string) $formPost->getBody());
        self::assertStringContainsString('name="state" value="form"', (string) $formPost->getBody());

        $unsupported = $auth->handle($this->buildAuthorizeRequest([
            'response_type' => 'token',
            'client_id' => 'web-app',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
            'state' => 'bad-response-type',
            'response_mode' => 'query.jwt',
        ]));
        self::assertSame(302, $unsupported->getStatusCode());
        $location = $unsupported->getHeaderLine('Location');
        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertIsString($query['response'] ?? null);
        $claims = $this->validateJarm($query['response']);
        self::assertSame('unsupported_response_type', $claims['error']);

        $badMode = $auth->handle($this->buildAuthorizeRequest([
            'response_type' => 'code',
            'client_id' => 'web-app',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
            'response_mode' => 'unknown.mode',
        ]));
        self::assertSame(302, $badMode->getStatusCode());
        self::assertStringContainsString('error=invalid_request', $badMode->getHeaderLine('Location'));

        [, $noJarmAuth] = $this->jarServer(false);
        $noJarm = $noJarmAuth->handle($this->buildAuthorizeRequest([
            'response_type' => 'code',
            'client_id' => 'web-app',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
            'response_mode' => 'query.jwt',
        ]));
        self::assertSame(302, $noJarm->getStatusCode());
        self::assertStringContainsString('error=invalid_request', $noJarm->getHeaderLine('Location'));
    }

    #[Test]
    public function serverMetadataExposesAdvancedFlowCapabilities(): void
    {
        $metadata = new ServerMetadata(
            issuer: 'https://auth.example.com',
            authorizationEndpoint: 'https://auth.example.com/authorize',
            tokenEndpoint: 'https://auth.example.com/token',
            pushedAuthorizationEndpoint: 'https://auth.example.com/par',
            deviceAuthorizationEndpoint: 'https://auth.example.com/device',
            deviceVerificationEndpoint: 'https://auth.example.com/device/verify',
            authorizationSigningAlgValues: ['RS256'],
            requirePushedAuthorizationRequests: true,
            requestParameterSupported: true,
            requestUriParameterSupported: true,
        );
        $data = $metadata->toArray();
        self::assertSame('https://auth.example.com/par', $data['pushed_authorization_request_endpoint']);
        self::assertSame('https://auth.example.com/device', $data['device_authorization_endpoint']);
        self::assertSame('https://auth.example.com/device/verify', $data['device_verification_endpoint']);
        self::assertContains('urn:ietf:params:oauth:grant-type:device_code', $data['grant_types_supported']);
        self::assertContains('query.jwt', $data['response_modes_supported']);
        self::assertContains('form_post.jwt', $data['response_modes_supported']);
        self::assertContains('jwt', $data['response_modes_supported']);
        self::assertTrue($data['request_parameter_supported']);
        self::assertTrue($data['request_uri_parameter_supported']);
        self::assertTrue($data['require_pushed_authorization_requests']);
        self::assertSame(['RS256'], $data['authorization_signing_alg_values_supported']);
        self::assertContains('ES256', $data['dpop_signing_alg_values_supported']);
        self::assertContains('EdDSA', $data['dpop_signing_alg_values_supported']);

        [$server] = $this->jarServer();
        $facadeMetadata = $server->metadata(
            'https://auth.example.com',
            'https://auth.example.com/authorize',
            'https://auth.example.com/token',
            pushedAuthorizationEndpoint: 'https://auth.example.com/par',
            deviceAuthorizationEndpoint: 'https://auth.example.com/device',
            authorizationSigningAlgValues: ['RS256'],
        );
        $facadeData = $facadeMetadata->toArray();
        self::assertSame('https://auth.example.com/par', $facadeData['pushed_authorization_request_endpoint']);
        self::assertSame('https://auth.example.com/device', $facadeData['device_authorization_endpoint']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateJarm(string $jwt): array
    {
        $manager = new JwtManager(
            new KeySet([new RsaKey($this->pem('server'), 'server-key', Algorithm::RS256)]),
            new JwtOptions(clock: $this->clock(), typ: null),
        );
        $validated = $manager->validate(
            $jwt,
            new JwtValidationOptions(
                leeway: 0,
                issuer: 'https://auth.example.com',
                audience: 'web-app',
                validateIat: true,
            ),
        );

        return $validated->getClaims();
    }
}
