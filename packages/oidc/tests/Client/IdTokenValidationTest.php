<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Client;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\JwksFetcher;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Exception\InvalidIdTokenException;
use Renesans\Oidc\Exception\InvalidStateException;
use Renesans\Oidc\Exception\OidcProviderException;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class IdTokenValidationTest extends OidcTestCase
{
    /**
     * @param array<string, mixed> $claimOverrides
     * @param array<string, mixed> $tokenOverrides
     * @param array<string, mixed> $optionOverrides
     * @param list<KeyInterface>|null $jwksKeys
     * @param (callable(array<string, mixed>, array<string, string>): array<string, mixed>)|null $responseMutator
     * @return array{client: OidcClient, http: FakeHttpClient, request: \Renesans\Oidc\Client\OidcAuthorizationRequest, result: \Renesans\Oidc\Client\OidcAuthenticationResult}
     */
    private function performExchange(
        KeyInterface $signingKey,
        array $claimOverrides = [],
        array $tokenOverrides = [],
        array $optionOverrides = [],
        ?array $jwksKeys = null,
        ?string $customIdToken = null,
        ?callable $responseMutator = null,
        ?int $advanceBeforeExchange = null,
    ): array {
        $http = new FakeHttpClient();
        $options = $this->oidcOptions($optionOverrides);
        $metadata = $this->providerMetadata();
        $jwksKeys ??= [$signingKey];
        $this->configureRoutes($http, $signingKey, $claimOverrides, $tokenOverrides, $jwksKeys, $customIdToken, $responseMutator);
        $discovery = new DiscoveryClient($http, null, $this->clock(), $metadata);
        $client = new OidcClient($options, $http, null, $discovery);
        $request = $client->createAuthorizationUrl(state: 'state-1', nonce: 'nonce-1');

        if ($advanceBeforeExchange !== null) {
            $this->now += $advanceBeforeExchange;
        }

        $result = $client->exchangeAuthorizationCode('code-1', 'state-1');

        return ['client' => $client, 'http' => $http, 'request' => $request, 'result' => $result];
    }

    /**
     * @param array<string, mixed> $claimOverrides
     * @param array<string, mixed> $tokenOverrides
     * @param list<KeyInterface> $jwksKeys
     * @param (callable(array<string, mixed>, array<string, string>): array<string, mixed>)|null $responseMutator
     */
    private function configureRoutes(
        FakeHttpClient $http,
        KeyInterface $signingKey,
        array $claimOverrides,
        array $tokenOverrides,
        array $jwksKeys,
        ?string $customIdToken,
        ?callable $responseMutator,
    ): void {
        $http->route(function (RequestInterface $request) use ($signingKey, $claimOverrides, $tokenOverrides, $jwksKeys, $customIdToken, $responseMutator): ResponseInterface {
            $uri = (string) $request->getUri();

            if (str_ends_with($uri, '/jwks')) {
                return $this->jsonResponse($this->jwksFor(...$jwksKeys));
            }

            if (str_ends_with($uri, '/token')) {
                $form = FakeHttpClient::formParams($request);
                $claims = array_merge([
                    'iss' => 'https://op.example.com',
                    'sub' => 'user-1',
                    'aud' => 'client-1',
                    'iat' => $this->now,
                    'exp' => $this->now + 3600,
                    'nonce' => 'nonce-1',
                ], $claimOverrides);

                foreach ($claims as $name => $value) {
                    if ($value === null) {
                        unset($claims[$name]);
                    }
                }

                $idToken = $customIdToken ?? $this->idToken($signingKey, $claims);
                $response = array_merge([
                    'access_token' => 'access-token-1',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                    'refresh_token' => 'refresh-token-1',
                    'scope' => 'openid profile email',
                    'id_token' => $idToken,
                ], $tokenOverrides);

                if ($responseMutator !== null) {
                    $response = $responseMutator($response, $form);
                }

                return $this->jsonResponse($response);
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
    }

    #[Test]
    public function exchangeValidatesRs256Es256AndEdDsaTokens(): void
    {
        foreach ([$this->rsaKey(), $this->ecKey(), $this->edKey()] as $key) {
            $result = $this->performExchange($key)['result'];
            $token = $result->token;

            self::assertSame('access-token-1', $token->accessToken);
            self::assertSame('access-token-1', $result->accessToken());
            self::assertSame('refresh-token-1', $token->refreshToken);
            self::assertSame('refresh-token-1', $result->refreshToken());
            self::assertSame($token->idToken, $result->idToken());
            self::assertSame('Bearer', $token->tokenType);
            self::assertSame($this->now + 3600, $token->expiresAt);
            self::assertSame(['openid', 'profile', 'email'], $token->scopes);
            self::assertSame('user-1', $result->subject());
            self::assertSame('user-1', $token->getSubject());
            self::assertSame('user-1', $token->claims->getSubject());
            self::assertSame('user-1', $token->idTokenClaims->getSubject());
            self::assertSame('user-1', $result->idTokenClaims()->getSubject());
            self::assertSame('https://op.example.com', $token->claims->getIssuer());
            self::assertSame(['client-1'], $token->claims->getAudience());
            self::assertSame($this->now, $token->claims->getIssuedAt());
            self::assertSame($this->now + 3600, $token->claims->getExpiration());
            self::assertSame('nonce-1', $token->claims->getNonce());
            self::assertSame('user-1', $token->claims->get('sub'));
            self::assertTrue($token->claims->has('sub'));
            self::assertFalse($token->claims->has('missing'));
            self::assertSame('fallback', $token->claims->get('missing', 'fallback'));
            self::assertSame('user-1', $token->claims['sub']);
            self::assertTrue(isset($token->claims['sub']));
            self::assertNull($token->claims['missing']);
            self::assertArrayHasKey('sub', $token->claims->toArray());
            self::assertTrue($token->hasRefreshToken());
            self::assertFalse($token->isExpired($this->now));
            self::assertSame(3600, $token->getExpiresIn($this->now));
            self::assertNull($result->userinfo());
        }
    }

    #[Test]
    public function exchangeSendsClientBasicAuthAndCodeVerifier(): void
    {
        $http = new FakeHttpClient();
        $signingKey = $this->rsaKey();
        $tokenRequest = null;
        $claims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
            'nonce' => 'nonce-1',
        ];
        $http->route(function (RequestInterface $request) use ($signingKey, $claims, &$tokenRequest): ResponseInterface {
            $uri = (string) $request->getUri();

            if (str_ends_with($uri, '/jwks')) {
                return $this->jsonResponse($this->jwksFor($signingKey));
            }

            if (str_ends_with($uri, '/token')) {
                $tokenRequest = $request;

                return $this->jsonResponse([
                    'access_token' => 'access-token-1',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                    'id_token' => $this->idToken($signingKey, $claims),
                ]);
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
        $discovery = new DiscoveryClient($http, null, $this->clock(), $this->providerMetadata());
        $client = new OidcClient($this->oidcOptions(), $http, null, $discovery);
        $request = $client->createAuthorizationUrl(state: 's', nonce: 'nonce-1');
        $client->exchangeAuthorizationCode('the-code', 's');

        self::assertInstanceOf(RequestInterface::class, $tokenRequest);
        self::assertSame('POST', $tokenRequest->getMethod());
        self::assertSame('https://op.example.com/token', (string) $tokenRequest->getUri());
        $expectedBasic = 'Basic ' . base64_encode(rawurlencode('client-1') . ':' . rawurlencode('client-secret'));
        self::assertSame($expectedBasic, $tokenRequest->getHeaderLine('Authorization'));
        $form = FakeHttpClient::formParams($tokenRequest);
        self::assertSame('authorization_code', $form['grant_type']);
        self::assertSame('the-code', $form['code']);
        self::assertSame('https://client.example/callback', $form['redirect_uri']);
        self::assertNotNull($request->codeVerifier);
        self::assertSame($request->codeVerifier, $form['code_verifier']);
    }

    #[Test]
    public function exchangeSupportsClientSecretPostAndPublicClient(): void
    {
        foreach ([
            [['tokenEndpointAuthMethod' => 'client_secret_post'], 'client-1', 'client-secret'],
            [['clientSecret' => null], 'client-1', null],
        ] as [$overrides, $clientId, $secret]) {
            $http = new FakeHttpClient();
            $signingKey = $this->rsaKey();
            $claims = [
                'iss' => 'https://op.example.com',
                'sub' => 'user-1',
                'aud' => $clientId,
                'iat' => $this->now,
                'exp' => $this->now + 3600,
                'nonce' => 'nonce-1',
            ];
            $form = null;
            $http->route(function (RequestInterface $request) use ($signingKey, $claims, &$form): ResponseInterface {
                $uri = (string) $request->getUri();

                if (str_ends_with($uri, '/jwks')) {
                    return $this->jsonResponse($this->jwksFor($signingKey));
                }

                if (str_ends_with($uri, '/token')) {
                    $form = FakeHttpClient::formParams($request);

                    return $this->jsonResponse([
                        'access_token' => 'access-token-1',
                        'id_token' => $this->idToken($signingKey, $claims),
                    ]);
                }

                return $this->jsonResponse(['error' => 'not_found'], 404);
            });
            $discovery = new DiscoveryClient($http, null, $this->clock(), $this->providerMetadata());
            $client = new OidcClient($this->oidcOptions($overrides), $http, null, $discovery);
            $client->createAuthorizationUrl(state: 's', nonce: 'nonce-1');
            $client->exchangeAuthorizationCode('code', 's');

            self::assertIsArray($form);
            self::assertSame($clientId, $form['client_id']);
            self::assertSame($secret, $form['client_secret'] ?? null);
            self::assertSame('', $http->lastRequest()->getHeaderLine('Authorization'));
        }
    }

    #[Test]
    public function invalidSignatureIsRejected(): void
    {
        $signing = $this->rsaKey('rsa-1');
        $other = $this->newRsaKey('rsa-1');

        $this->expectException(InvalidIdTokenException::class);
        $this->performExchange($signing, jwksKeys: [$other]);
    }

    #[Test]
    public function tamperedTokenIsRejected(): void
    {
        $key = $this->rsaKey();
        $claims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
            'nonce' => 'nonce-1',
        ];
        $token = $this->idToken($key, $claims);
        $parts = explode('.', $token);
        $parts[1] = Base64Url::encode(json_encode([
            'iss' => 'https://op.example.com',
            'sub' => 'attacker',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
            'nonce' => 'nonce-1',
        ], JSON_THROW_ON_ERROR));

        $this->expectException(InvalidIdTokenException::class);
        $this->performExchange($key, customIdToken: implode('.', $parts));
    }

    #[Test]
    public function claimMismatchesAreRejected(): void
    {
        $key = $this->rsaKey();
        $cases = [
            'issuer' => ['iss' => 'https://other.example.com'],
            'audience' => ['aud' => 'other-client'],
            'audience array' => ['aud' => ['other-client']],
            'nonce' => ['nonce' => 'other-nonce'],
            'nonce missing' => ['nonce' => null],
            'subject missing' => ['sub' => null],
            'subject empty' => ['sub' => ''],
            'azp mismatch' => ['aud' => ['client-1', 'other'], 'azp' => 'client-1-x'],
            'azp wrong' => ['azp' => 'other-client'],
            'multiple aud without azp' => ['aud' => ['client-1', 'other']],
            'expired' => ['exp' => $this->now - 31],
            'iat future' => ['iat' => $this->now + 31],
            'nbf future' => ['nbf' => $this->now + 31],
            'bad aud type' => ['aud' => 123],
            'exp missing' => ['exp' => null],
        ];

        foreach ($cases as $name => $overrides) {
            try {
                $this->performExchange($key, $overrides);
                self::fail('Expected invalid ID token for ' . $name);
            } catch (InvalidIdTokenException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function acceptableClaimVariationsPass(): void
    {
        $key = $this->rsaKey();
        $result = $this->performExchange($key, [
            'aud' => ['client-1', 'other-client'],
            'azp' => 'client-1',
            'exp' => $this->now - 29,
            'iat' => $this->now + 29,
            'nbf' => $this->now + 29,
        ]);

        self::assertSame('client-1', $result['result']->claims->get('azp'));

        $result = $this->performExchange($key, ['exp' => $this->now - 10]);
        self::assertSame('user-1', $result['result']->subject());
    }

    #[Test]
    public function missingAndMalformedIdTokenAreRejected(): void
    {
        $key = $this->rsaKey();

        foreach (['missing' => null, 'empty' => '', 'not-string' => 123] as $value) {
            try {
                $this->performExchange($key, tokenOverrides: ['id_token' => $value]);
                self::fail('Expected missing id_token failure');
            } catch (InvalidIdTokenException) {
                self::addToAssertionCount(1);
            }
        }

        foreach (['not-a-jwt', 'a.b', 'a.b.c.d', '!!.!!.!!'] as $bad) {
            try {
                $this->performExchange($key, customIdToken: $bad);
                self::fail('Expected malformed id_token failure');
            } catch (InvalidIdTokenException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function atHashAndCHashAreVerifiedWhenPresent(): void
    {
        $key = $this->rsaKey();
        $valid = $this->performExchange($key, [
            'at_hash' => $this->leftHalfHash(Algorithm::RS256, 'access-token-1'),
            'c_hash' => $this->leftHalfHash(Algorithm::RS256, 'code-1'),
        ]);
        self::assertSame(
            $this->leftHalfHash(Algorithm::RS256, 'access-token-1'),
            $valid['result']->claims->get('at_hash'),
        );

        $cases = [
            'at_hash mismatch' => ['at_hash' => $this->leftHalfHash(Algorithm::RS256, 'other-token')],
            'c_hash mismatch' => ['c_hash' => $this->leftHalfHash(Algorithm::RS256, 'other-code')],
            'at_hash wrong type' => ['at_hash' => 123],
            'c_hash empty' => ['c_hash' => ''],
        ];

        foreach ($cases as $name => $overrides) {
            try {
                $this->performExchange($key, $overrides);
                self::fail('Expected hash failure for ' . $name);
            } catch (InvalidIdTokenException) {
                self::addToAssertionCount(1);
            }
        }

        $ec = $this->performExchange($this->ecKey(), [
            'at_hash' => $this->leftHalfHash(Algorithm::ES256, 'access-token-1'),
        ]);
        self::assertSame('user-1', $ec['result']->subject());

        $ed = $this->performExchange($this->edKey(), [
            'at_hash' => $this->leftHalfHash(Algorithm::EdDSA, 'access-token-1'),
        ]);
        self::assertSame('user-1', $ed['result']->subject());
    }

    #[Test]
    public function maxAgeRequiresFreshAuthTime(): void
    {
        $key = $this->rsaKey();
        $fresh = $this->performExchange($key, [
            'auth_time' => $this->now - 50,
        ], optionOverrides: ['maxAge' => 100]);
        self::assertSame($this->now - 50, $fresh['result']->claims->get('auth_time'));

        $cases = [
            'too old' => ['auth_time' => $this->now - 131],
            'missing auth_time' => ['auth_time' => null],
            'future auth_time' => ['auth_time' => $this->now + 31],
            'auth_time wrong type' => ['auth_time' => 'now'],
        ];

        foreach ($cases as $name => $overrides) {
            try {
                $this->performExchange($key, $overrides, optionOverrides: ['maxAge' => 100]);
                self::fail('Expected max_age failure for ' . $name);
            } catch (InvalidIdTokenException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function unknownKidTriggersSingleJwksRefresh(): void
    {
        $http = new FakeHttpClient();
        $oldKey = $this->rsaKey('old-kid');
        $newKey = $this->rsaKey('new-kid');
        $jwksCalls = 0;
        $claims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
            'nonce' => 'nonce-1',
        ];
        $http->route(function (RequestInterface $request) use ($oldKey, $newKey, &$jwksCalls, $claims): ResponseInterface {
            $uri = (string) $request->getUri();

            if (str_ends_with($uri, '/jwks')) {
                $jwksCalls++;

                return $jwksCalls === 1
                    ? $this->jsonResponse($this->jwksFor($oldKey))
                    : $this->jsonResponse($this->jwksFor($oldKey, $newKey));
            }

            if (str_ends_with($uri, '/token')) {
                return $this->jsonResponse([
                    'access_token' => 'access-token-1',
                    'id_token' => $this->idToken($newKey, $claims),
                ]);
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
        $discovery = new DiscoveryClient($http, null, $this->clock(), $this->providerMetadata());
        $client = new OidcClient($this->oidcOptions(), $http, null, $discovery);
        $client->createAuthorizationUrl(state: 's', nonce: 'nonce-1');
        $result = $client->exchangeAuthorizationCode('code', 's');

        self::assertSame('user-1', $result->subject());
        self::assertSame(2, $jwksCalls);
        self::assertSame(3, $http->requestCount());
    }

    #[Test]
    public function unknownKidStormIsThrottledAndRotationIsPickedUpAfterCooldown(): void
    {
        $http = new FakeHttpClient();
        $oldKey = $this->rsaKey('old-kid');
        $newKey = $this->rsaKey('new-kid');
        $jwksCalls = 0;
        $http->route(function (RequestInterface $request) use ($oldKey, $newKey, &$jwksCalls): ResponseInterface {
            if (str_ends_with((string) $request->getUri(), '/jwks')) {
                $jwksCalls++;

                return $this->jsonResponse($jwksCalls >= 3 ? $this->jwksFor($oldKey, $newKey) : $this->jwksFor($oldKey));
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
        $metadata = $this->providerMetadata();
        $fetcher = new JwksFetcher($http, $this->clock(), 3600, null, false, false, 30);
        $validator = new \Renesans\Oidc\Client\IdTokenValidator($this->oidcOptions(), $fetcher, $this->clock());
        $claims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
        ];
        $validator->validate($this->idToken($oldKey, $claims), $metadata);
        self::assertSame(1, $jwksCalls);

        $payload = Base64Url::encode(json_encode($claims, JSON_THROW_ON_ERROR));

        for ($i = 0; $i < 25; $i++) {
            $header = Base64Url::encode(json_encode([
                'alg' => 'RS256',
                'typ' => 'JWT',
                'kid' => 'unknown-' . $i,
            ], JSON_THROW_ON_ERROR));
            $token = $header . '.' . $payload . '.' . Base64Url::encode('invalid-signature');

            try {
                $validator->validate($token, $metadata);
                self::fail('Expected unknown kid rejection');
            } catch (InvalidIdTokenException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame(2, $jwksCalls);

        $this->now += 30;
        $valid = $validator->validate($this->idToken($newKey, $claims), $metadata);

        self::assertSame('user-1', $valid->getSubject());
        self::assertSame(3, $jwksCalls);
    }

    #[Test]
    public function algorithmConfusionAndNoneAreRejected(): void
    {
        $key = $this->rsaKey('rsa-1');
        $claims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
            'nonce' => 'nonce-1',
        ];

        $hmacKey = new HmacKey('0123456789abcdef0123456789abcdef', 'rsa-1', Algorithm::HS256);
        $hmacToken = (new JwtManager(new KeySet([$hmacKey]), new JwtOptions(algorithm: Algorithm::HS256, clock: $this->clock())))
            ->issue($claims, algorithm: 'HS256');

        $header = Base64Url::encode(json_encode(['alg' => 'none', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = Base64Url::encode(json_encode($claims, JSON_THROW_ON_ERROR));
        $noneToken = $header . '.' . $payload . '.x';

        $psHeader = Base64Url::encode(json_encode(['alg' => 'PS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $unsupportedToken = $psHeader . '.' . $payload . '.x';

        foreach ([$hmacToken, $noneToken, $unsupportedToken] as $token) {
            try {
                $this->performExchange($key, customIdToken: $token);
                self::fail('Expected algorithm rejection');
            } catch (InvalidIdTokenException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function algorithmNotAdvertisedByMetadataIsRejected(): void
    {
        $key = $this->rsaKey();
        $claims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
            'nonce' => 'nonce-1',
        ];
        $token = $this->idToken($key, $claims);
        $http = new FakeHttpClient();
        $http->route(function (RequestInterface $request) use ($key, $token): ResponseInterface {
            $uri = (string) $request->getUri();

            if (str_ends_with($uri, '/jwks')) {
                return $this->jsonResponse($this->jwksFor($key));
            }

            return $this->jsonResponse([
                'access_token' => 'access-token-1',
                'id_token' => $token,
            ]);
        });
        $metadata = $this->providerMetadata(['id_token_signing_alg_values_supported' => ['ES256']]);
        $discovery = new DiscoveryClient($http, null, $this->clock(), $metadata);
        $client = new OidcClient($this->oidcOptions(), $http, null, $discovery);
        $client->createAuthorizationUrl(state: 's', nonce: 'nonce-1');

        $this->expectException(InvalidIdTokenException::class);
        $client->exchangeAuthorizationCode('code', 's');
    }

    #[Test]
    public function stateReplayAndExpiryAreRejected(): void
    {
        $http = new FakeHttpClient();
        $key = $this->rsaKey();
        $this->configureRoutes($http, $key, [], [], [$key], null, null);
        $discovery = new DiscoveryClient($http, null, $this->clock(), $this->providerMetadata());
        $client = new OidcClient($this->oidcOptions(), $http, null, $discovery);
        $client->createAuthorizationUrl(state: 'state-1', nonce: 'nonce-1');

        try {
            $client->exchangeAuthorizationCode('code-1', 'wrong-state');
            self::fail('Expected invalid state');
        } catch (InvalidStateException) {
            self::addToAssertionCount(1);
        }

        $client->exchangeAuthorizationCode('code-1', 'state-1');
        $requestsAfterSuccess = $http->requestCount();

        try {
            $client->exchangeAuthorizationCode('code-2', 'state-1');
            self::fail('Expected replayed state rejection');
        } catch (InvalidStateException) {
            self::addToAssertionCount(1);
        }

        self::assertSame($requestsAfterSuccess, $http->requestCount());

        $client->createAuthorizationUrl(state: 'state-2', nonce: 'nonce-2');
        $this->now += 600;

        try {
            $client->exchangeAuthorizationCode('code-3', 'state-2');
            self::fail('Expected expired state rejection');
        } catch (InvalidStateException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function tokenEndpointErrorsThrowProviderException(): void
    {
        $key = $this->rsaKey();

        $http = new FakeHttpClient();
        $http->route(function (RequestInterface $request): ResponseInterface {
            if (str_ends_with((string) $request->getUri(), '/token')) {
                return $this->jsonResponse(['error' => 'invalid_grant', 'error_description' => 'Bad code'], 400);
            }

            return $this->jsonResponse(['keys' => []], 200);
        });
        $discovery = new DiscoveryClient($http, null, $this->clock(), $this->providerMetadata());
        $client = new OidcClient($this->oidcOptions(), $http, null, $discovery);
        $client->createAuthorizationUrl(state: 's', nonce: 'n');

        try {
            $client->exchangeAuthorizationCode('bad', 's');
            self::fail('Expected token endpoint error');
        } catch (OidcProviderException $exception) {
            self::assertSame(400, $exception->getHttpStatus());
            self::assertSame('invalid_grant', $exception->getError());
            self::assertSame('Bad code', $exception->getErrorDescription());
            self::assertStringContainsString('invalid_grant', $exception->getMessage());
        }
    }

    #[Test]
    public function tokenEndpointMalformedResponseAndMissingAccessTokenThrow(): void
    {
        $key = $this->rsaKey();

        $http = new FakeHttpClient();
        $http->route(function (RequestInterface $request) use ($key): ResponseInterface {
            if (str_ends_with((string) $request->getUri(), '/token')) {
                return $this->jsonResponse('{broken', 200);
            }

            return $this->jsonResponse($this->jwksFor($key));
        });
        $discovery = new DiscoveryClient($http, null, $this->clock(), $this->providerMetadata());
        $client = new OidcClient($this->oidcOptions(), $http, null, $discovery);
        $client->createAuthorizationUrl(state: 's', nonce: 'n');

        try {
            $client->exchangeAuthorizationCode('code', 's');
            self::fail('Expected invalid JSON error');
        } catch (OidcProviderException $exception) {
            self::assertStringContainsString('invalid JSON', $exception->getMessage());
        }

        $http = new FakeHttpClient();
        $http->route(function (RequestInterface $request) use ($key): ResponseInterface {
            if (str_ends_with((string) $request->getUri(), '/token')) {
                return $this->jsonResponse(['id_token' => 'x']);
            }

            return $this->jsonResponse($this->jwksFor($key));
        });
        $discovery = new DiscoveryClient($http, null, $this->clock(), $this->providerMetadata());
        $client = new OidcClient($this->oidcOptions(), $http, null, $discovery);
        $client->createAuthorizationUrl(state: 's', nonce: 'n');

        $this->expectException(OidcProviderException::class);
        $client->exchangeAuthorizationCode('code', 's');
    }

    #[Test]
    public function validatorRejectsMalformedHeaderSegmentsAndNonStringHeaderKeys(): void
    {
        $key = $this->rsaKey();
        $metadata = $this->providerMetadata();
        $validator = new \Renesans\Oidc\Client\IdTokenValidator(
            $this->oidcOptions(),
            new \Renesans\Oidc\Client\JwksFetcher(new FakeHttpClient(), $this->clock()),
            $this->clock(),
        );
        $numericHeader = \Renesans\Jwt\Base64Url::encode('{"0":"x","alg":"RS256"}');
        $payload = \Renesans\Jwt\Base64Url::encode('{"iss":"https://op.example.com","sub":"user-1","aud":"client-1","iat":1700000000,"exp":1700003600}');

        foreach (['a.b', 'a.b.c.d', '.b.c', 'a..c', 'a.b.', $numericHeader . '.' . $payload . '.sig'] as $token) {
            try {
                $validator->validate($token, $metadata);
                self::fail('Expected invalid ID token for ' . $token);
            } catch (InvalidIdTokenException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
