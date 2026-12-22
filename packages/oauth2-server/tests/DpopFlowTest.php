<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\EdDsaKey;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\OAuth2\Server\AccessTokenContext;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Dpop\DpopKeyThumbprint;
use Renesans\OAuth2\Server\Dpop\DpopProof;
use Renesans\OAuth2\Server\Dpop\InMemoryDpopReplayStore;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;

final class DpopFlowTest extends OAuthTestCase
{
    private static ?string $ecPem = null;

    private static ?string $ec2Pem = null;

    private static ?string $rsaPem = null;

    private function ecKey(string $which = 'first'): EcKey
    {
        if ($which === 'second') {
            if (self::$ec2Pem === null) {
                self::$ec2Pem = $this->newPem(OPENSSL_KEYTYPE_EC, 'prime256v1');
            }

            return new EcKey(self::$ec2Pem);
        }

        if (self::$ecPem === null) {
            self::$ecPem = $this->newPem(OPENSSL_KEYTYPE_EC, 'prime256v1');
        }

        return new EcKey(self::$ecPem);
    }

    private function rsaKey(): RsaKey
    {
        if (self::$rsaPem === null) {
            self::$rsaPem = $this->newPem(OPENSSL_KEYTYPE_RSA);
        }

        return new RsaKey(self::$rsaPem);
    }

    private function newPem(int $type, ?string $curve = null): string
    {
        $config = ['private_key_type' => $type];
        if ($type === OPENSSL_KEYTYPE_RSA) {
            $config['private_key_bits'] = 2048;
        }
        if ($curve !== null) {
            $config['curve_name'] = $curve;
        }
        $resource = openssl_pkey_new($config);
        self::assertNotFalse($resource);
        $pem = '';
        self::assertTrue(openssl_pkey_export($resource, $pem));

        return $pem;
    }

    /**
     * @return array{0: OAuth2Server, 1: AuthorizationEndpoint, 2: TokenEndpoint, 3: ServerOptions, 4: DpopProofBuilder}
     */
    private function dpopServer(): array
    {
        $serverKey = $this->rsaKey();
        $jwtManager = new JwtManager(
            new KeySet([$serverKey]),
            new JwtOptions(issuer: 'https://auth.example.com', audience: 'https://auth.example.com', algorithm: Algorithm::RS256, clock: $this->clock()),
        );
        $options = new ServerOptions(
            issuer: 'https://auth.example.com',
            clock: $this->clock(),
            allowedScopes: ['openid', 'read', 'write'],
            jwtManager: $jwtManager,
            jwtAlgorithm: 'RS256',
            dpopProofLifetime: 300,
        );
        $clients = new InMemoryClientStore();
        $clients->addClient(Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback'],
            ['openid', 'read', 'write'],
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
        $codes = new InMemoryAuthorizationCodeStore($this->clock());
        $accessTokens = new InMemoryAccessTokenStore($this->clock());
        $refreshTokens = new InMemoryRefreshTokenStore($this->clock());
        $server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $options);
        $auth = $server->authorizationEndpointWithDecision(
            fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-1'),
        );
        $builder = new DpopProofBuilder($this->ecKey());

        return [$server, $auth, $server->tokenEndpoint(), $options, $builder];
    }

    #[Test]
    public function dpopThumbprintMatchesRfc7638Canonicalization(): void
    {
        $builder = new DpopProofBuilder($this->ecKey());
        $jwk = $builder->jwk();
        self::assertSame('EC', $jwk['kty']);
        self::assertArrayNotHasKey('d', $jwk);
        self::assertSame(43, strlen($builder->thumbprint()));
        self::assertTrue(DpopKeyThumbprint::isValid($builder->thumbprint()));
        self::assertSame($builder->thumbprint(), DpopKeyThumbprint::fromJwk($jwk));
        self::assertSame(
            $builder->thumbprint(),
            DpopKeyThumbprint::fromJwk(array_reverse($jwk, true)),
        );

        $rsaBuilder = new DpopProofBuilder($this->rsaKey(), Algorithm::RS256);
        self::assertSame($rsaBuilder->thumbprint(), DpopKeyThumbprint::fromJwk($rsaBuilder->jwk()));
        $edBuilder = new DpopProofBuilder(EdDsaKey::fromSeed(str_repeat("\x05", 32)), Algorithm::EdDSA);
        self::assertSame($edBuilder->thumbprint(), DpopKeyThumbprint::fromJwk($edBuilder->jwk()));

        foreach ([
            ['kty' => 'EC', 'd' => 'private', 'crv' => 'P-256', 'x' => 'a', 'y' => 'b'],
            ['kty' => 'oct', 'k' => 'secret'],
            ['kty' => 'RSA'],
            [],
        ] as $invalid) {
            try {
                DpopKeyThumbprint::fromJwk($invalid);
                self::fail('Expected DpopException');
            } catch (\Renesans\OAuth2\Server\Dpop\DpopException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function authorizationCodeWithDpopJktIssuesBoundTokensAndEnforcesProof(): void
    {
        [$server, $auth, $token, , $builder] = $this->dpopServer();
        $jkt = $builder->thumbprint();

        $authResponse = $auth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'response_type' => 'code',
                'client_id' => 'web-app',
                'redirect_uri' => 'https://client.example/callback',
                'scope' => 'read write',
                'state' => 'state-dpop',
                'dpop_jkt' => $jkt,
            ]),
        ));
        self::assertSame(302, $authResponse->getStatusCode());
        $query = [];
        parse_str((string) parse_url($authResponse->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        self::assertIsString($query['code']);

        $baseParams = [
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => 'https://client.example/callback',
        ];

        $missing = $token->handle($this->tokenRequest($baseParams, 'web-app', 'app-secret'));
        self::assertSame(400, $missing->getStatusCode());
        self::assertSame('invalid_dpop_proof', $this->decodeJson($missing)['error']);

        $wrongKey = $token->handle($this->tokenRequest($baseParams, 'web-app', 'app-secret')
            ->withHeader('DPoP', (new DpopProofBuilder($this->ecKey('second')))->build('POST', 'https://auth.example.com/token', now: $this->now)));
        self::assertSame(400, $wrongKey->getStatusCode());
        self::assertSame('invalid_dpop_proof', $this->decodeJson($wrongKey)['error']);

        $proof = $builder->build('POST', 'https://auth.example.com/token', now: $this->now);
        $response = $token->handle($this->tokenRequest($baseParams, 'web-app', 'app-secret')->withHeader('DPoP', $proof));
        self::assertSame(200, $response->getStatusCode());
        $tokens = $this->decodeJson($response);
        self::assertSame('DPoP', $tokens['token_type']);
        self::assertIsString($tokens['access_token']);
        self::assertIsString($tokens['refresh_token']);

        $access = $server->accessTokens()->findByToken($tokens['access_token']);
        self::assertNotNull($access);
        self::assertSame($jkt, $access->dpopJkt);
        self::assertSame('DPoP', $access->tokenType);
        $jwtPayload = json_decode(Base64Url::decode(explode('.', $tokens['access_token'])[1]), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['jkt' => $jkt], $jwtPayload['cnf']);
        $refresh = $server->refreshTokens()->findByToken($tokens['refresh_token']);
        self::assertNotNull($refresh);
        self::assertSame($jkt, $refresh->dpopJkt);

        $replayProof = $token->handle($this->formPost([
            'grant_type' => 'client_credentials',
            'scope' => 'read',
            'client_id' => 'service',
            'client_secret' => 'service-secret',
        ])->withHeader('DPoP', $proof));
        self::assertSame(400, $replayProof->getStatusCode());
        self::assertSame('invalid_dpop_proof', $this->decodeJson($replayProof)['error']);

        $refreshMissingProof = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $refreshMissingProof->getStatusCode());
        self::assertSame('invalid_dpop_proof', $this->decodeJson($refreshMissingProof)['error']);

        $refreshWrongKey = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
        ], 'web-app', 'app-secret')->withHeader(
            'DPoP',
            (new DpopProofBuilder($this->ecKey('second')))->build('POST', 'https://auth.example.com/token', now: $this->now),
        ));
        self::assertSame(400, $refreshWrongKey->getStatusCode());
        self::assertSame('invalid_dpop_proof', $this->decodeJson($refreshWrongKey)['error']);

        $refreshResponse = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
        ], 'web-app', 'app-secret')->withHeader(
            'DPoP',
            $builder->build('POST', 'https://auth.example.com/token', now: $this->now),
        ));
        self::assertSame(200, $refreshResponse->getStatusCode());
        $refreshed = $this->decodeJson($refreshResponse);
        self::assertSame('DPoP', $refreshed['token_type']);
        $refreshedAccess = $server->accessTokens()->findByToken($refreshed['access_token']);
        self::assertNotNull($refreshedAccess);
        self::assertSame($jkt, $refreshedAccess->dpopJkt);
    }

    #[Test]
    public function dpopProofValidationRejectsMalformedClaimsAndAlgorithms(): void
    {
        [, , $token, , $builder] = $this->dpopServer();
        $now = $this->now;
        $jwk = $builder->jwk();
        $validProof = $builder->build('POST', 'https://auth.example.com/token', now: $now);

        $first = $this->decodeJson($token->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
            'scope' => 'read',
        ], 'service', 'service-secret')->withHeader('DPoP', $validProof)));
        self::assertSame('DPoP', $first['token_type']);

        $cases = [
            $builder->build('GET', 'https://auth.example.com/token', now: $now),
            $builder->build('POST', 'https://other.example/token', now: $now),
            $builder->build('POST', 'https://auth.example.com/token', now: $now - 301),
            $builder->build('POST', 'https://auth.example.com/token', now: $now + 301),
            $this->rawDpop(['typ' => 'JWT', 'alg' => 'ES256', 'jwk' => $jwk], ['jti' => 'x', 'htm' => 'POST', 'htu' => 'https://auth.example.com/token', 'iat' => $now]),
            $this->rawDpop(['typ' => 'dpop+jwt', 'alg' => 'none', 'jwk' => $jwk], ['jti' => 'x', 'htm' => 'POST', 'htu' => 'https://auth.example.com/token', 'iat' => $now]),
            $this->rawDpop(['typ' => 'dpop+jwt', 'alg' => 'HS256', 'jwk' => $jwk], ['jti' => 'x', 'htm' => 'POST', 'htu' => 'https://auth.example.com/token', 'iat' => $now]),
            $this->rawDpop(['typ' => 'dpop+jwt', 'alg' => 'ES256'], ['jti' => 'x', 'htm' => 'POST', 'htu' => 'https://auth.example.com/token', 'iat' => $now]),
            $this->rawDpop(['typ' => 'dpop+jwt', 'alg' => 'ES256', 'jwk' => ['kty' => 'EC', 'd' => 'secret']], ['jti' => 'x', 'htm' => 'POST', 'htu' => 'https://auth.example.com/token', 'iat' => $now]),
            $this->rawDpop(['typ' => 'dpop+jwt', 'alg' => 'ES256', 'jwk' => $jwk], ['jti' => 'x', 'htm' => 'POST', 'htu' => 'https://auth.example.com/token?x=1', 'iat' => $now]),
            $this->rawDpop(['typ' => 'dpop+jwt', 'alg' => 'ES256', 'jwk' => $jwk], ['jti' => 'x', 'htm' => 'POST', 'iat' => $now]),
        ];

        foreach ($cases as $proof) {
            $response = $token->handle($this->tokenRequest([
                'grant_type' => 'client_credentials',
                'scope' => 'read',
            ], 'service', 'service-secret')->withHeader('DPoP', $proof));
            self::assertSame(400, $response->getStatusCode());
            self::assertSame('invalid_dpop_proof', $this->decodeJson($response)['error']);
        }
    }

    #[Test]
    public function dpopMiddlewareAcceptsBoundTokenWithValidProofAndRejectsReuse(): void
    {
        [$server, , $token, , $builder] = $this->dpopServer();
        $jkt = $builder->thumbprint();
        $tokenResponse = $token->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
            'scope' => 'read',
        ], 'service', 'service-secret')->withHeader(
            'DPoP',
            $builder->build('POST', 'https://auth.example.com/token', now: $this->now),
        ));
        $tokens = $this->decodeJson($tokenResponse);
        $accessToken = $tokens['access_token'];
        self::assertIsString($accessToken);

        $capture = new class () implements RequestHandlerInterface {
            public ?ServerRequestInterface $request = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->request = $request;

                return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
            }
        };

        $middleware = $server->dpopMiddleware(['read']);
        $proof = $builder->build('GET', 'https://api.example.com/resource?page=1', accessToken: $accessToken, now: $this->now);
        $request = new ServerRequest('GET', 'https://api.example.com/resource?page=1', [
            'Authorization' => 'DPoP ' . $accessToken,
            'DPoP' => $proof,
        ]);

        $response = $middleware->process($request, $capture);
        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($capture->request);
        $context = $capture->request->getAttribute(AccessTokenContext::class);
        self::assertInstanceOf(AccessTokenContext::class, $context);
        self::assertSame('service', $context->clientId);
        self::assertSame($jkt, $capture->request->getAttribute('oauth2.dpop_jkt'));

        $replay = $middleware->process($request, $capture);
        self::assertSame(401, $replay->getStatusCode());
        self::assertSame('invalid_dpop_proof', $this->decodeJson($replay)['error']);
        self::assertStringStartsWith('DPoP ', $replay->getHeaderLine('WWW-Authenticate'));

        $bearer = $middleware->process(new ServerRequest('GET', 'https://api.example.com/resource', [
            'Authorization' => 'Bearer ' . $accessToken,
            'DPoP' => $builder->build('GET', 'https://api.example.com/resource', accessToken: $accessToken, now: $this->now),
        ]), $capture);
        self::assertSame(401, $bearer->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($bearer)['error']);

        $missingProof = $middleware->process(new ServerRequest('GET', 'https://api.example.com/resource', [
            'Authorization' => 'DPoP ' . $accessToken,
        ]), $capture);
        self::assertSame(401, $missingProof->getStatusCode());
        self::assertSame('invalid_dpop_proof', $this->decodeJson($missingProof)['error']);

        $badAth = $middleware->process(new ServerRequest('GET', 'https://api.example.com/resource', [
            'Authorization' => 'DPoP ' . $accessToken,
            'DPoP' => $builder->build('GET', 'https://api.example.com/resource', accessToken: 'other-token', now: $this->now),
        ]), $capture);
        self::assertSame(401, $badAth->getStatusCode());
        self::assertSame('invalid_dpop_proof', $this->decodeJson($badAth)['error']);

        $badHtu = $middleware->process(new ServerRequest('GET', 'https://api.example.com/resource', [
            'Authorization' => 'DPoP ' . $accessToken,
            'DPoP' => $builder->build('GET', 'https://api.example.com/other', accessToken: $accessToken, now: $this->now),
        ]), $capture);
        self::assertSame(401, $badHtu->getStatusCode());

        $wrongKey = $middleware->process(new ServerRequest('GET', 'https://api.example.com/resource', [
            'Authorization' => 'DPoP ' . $accessToken,
            'DPoP' => (new DpopProofBuilder($this->ecKey('second')))->build('GET', 'https://api.example.com/resource', accessToken: $accessToken, now: $this->now),
        ]), $capture);
        self::assertSame(401, $wrongKey->getStatusCode());
        self::assertSame('invalid_dpop_proof', $this->decodeJson($wrongKey)['error']);

        $insufficient = $server->dpopMiddleware(['write'])->process(new ServerRequest('GET', 'https://api.example.com/resource', [
            'Authorization' => 'DPoP ' . $accessToken,
            'DPoP' => $builder->build('GET', 'https://api.example.com/resource', accessToken: $accessToken, now: $this->now),
        ]), $capture);
        self::assertSame(403, $insufficient->getStatusCode());
        self::assertSame('insufficient_scope', $this->decodeJson($insufficient)['error']);

        $bearerMiddleware = $server->bearerMiddleware(['read']);
        $bearerRejected = $bearerMiddleware->process(new ServerRequest('GET', 'https://api.example.com/resource', [
            'Authorization' => 'Bearer ' . $accessToken,
        ]), $capture);
        self::assertSame(401, $bearerRejected->getStatusCode());
        self::assertSame('invalid_token', $this->decodeJson($bearerRejected)['error']);

        $opaque = $server->tokenService()->issueAccessToken('service', null, \Renesans\OAuth2\Server\Model\ScopeSet::fromString('read'));
        $notBound = $middleware->process(new ServerRequest('GET', 'https://api.example.com/resource', [
            'Authorization' => 'DPoP ' . $opaque->value,
            'DPoP' => $builder->build('GET', 'https://api.example.com/resource', accessToken: $opaque->value, now: $this->now),
        ]), $capture);
        self::assertSame(401, $notBound->getStatusCode());
        self::assertSame('invalid_token', $this->decodeJson($notBound)['error']);
    }

    #[Test]
    public function dpopSupportsRsaAndEdDsaProofs(): void
    {
        [, , $token] = $this->dpopServer();
        $keys = [
            new DpopProofBuilder($this->rsaKey(), Algorithm::RS256),
            new DpopProofBuilder(EdDsaKey::fromSeed(str_repeat("\x09", 32)), Algorithm::EdDSA),
        ];

        foreach ($keys as $builder) {
            $jkt = $builder->thumbprint();
            $proof = $builder->build('POST', 'https://auth.example.com/token', now: $this->now);
            $response = $token->handle($this->tokenRequest([
                'grant_type' => 'client_credentials',
                'scope' => 'read',
            ], 'service', 'service-secret')->withHeader('DPoP', $proof));
            self::assertSame(200, $response->getStatusCode());
            $body = $this->decodeJson($response);
            self::assertSame('DPoP', $body['token_type']);
            $payload = json_decode(Base64Url::decode(explode('.', $body['access_token'])[1]), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['jkt' => $jkt], $payload['cnf']);

            $verified = DpopProof::verify($proof, 'POST', 'https://auth.example.com/token', $this->now, 300);
            self::assertSame($jkt, $verified->jkt);
            self::assertSame($builder->algorithm(), $verified->algorithm);
        }

        $replayStore = new InMemoryDpopReplayStore($this->clock());
        self::assertTrue($replayStore->consume('jti-1', $this->now + 60));
        self::assertFalse($replayStore->consume('jti-1', $this->now + 60));
        self::assertSame(1, $replayStore->count());
        $replayStore->purge($this->now + 61);
        self::assertSame(0, $replayStore->count());
    }

    #[Test]
    public function dpopProofCacheHandlesRotationTamperingAndCanonicalThumbprintFallback(): void
    {
        $builder = new DpopProofBuilder($this->ecKey());
        $first = $builder->build('POST', 'https://auth.example.com/token', now: $this->now);
        $second = $builder->build('POST', 'https://auth.example.com/token', now: $this->now);
        $verifiedFirst = DpopProof::verify($first, 'POST', 'https://auth.example.com/token', $this->now);
        $verifiedSecond = DpopProof::verify($second, 'POST', 'https://auth.example.com/token', $this->now);
        self::assertSame($verifiedFirst->jkt, $verifiedSecond->jkt);
        self::assertNotSame($verifiedFirst->jti, $verifiedSecond->jti);

        $parts = explode('.', $first);
        $claims = json_decode(Base64Url::decode($parts[1]), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($claims);
        $claims['jti'] = 'tampered-jti';
        $tampered = $parts[0] . '.' . Base64Url::encode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) . '.' . $parts[2];

        try {
            DpopProof::verify($tampered, 'POST', 'https://auth.example.com/token', $this->now);
            self::fail('Tampered DPoP claims accepted');
        } catch (
            \Renesans\OAuth2\Server\Dpop\DpopException
        ) {
            self::addToAssertionCount(1);
        }

        $otherBuilder = new DpopProofBuilder($this->ecKey('second'));
        $otherProof = $otherBuilder->build('POST', 'https://auth.example.com/token', now: $this->now);
        self::assertSame($otherBuilder->thumbprint(), DpopProof::verify($otherProof, 'POST', 'https://auth.example.com/token', $this->now)->jkt);

        try {
            DpopProof::verify($first, 'POST', 'https://auth.example.com/token', $this->now, expectedJkt: $otherBuilder->thumbprint());
            self::fail('DPoP expected jkt mismatch accepted');
        } catch (
            \Renesans\OAuth2\Server\Dpop\DpopException
        ) {
            self::addToAssertionCount(1);
        }

        $jwk = $builder->jwk();
        self::assertSame(
            DpopKeyThumbprint::fromJwk($jwk),
            DpopKeyThumbprint::fromJwk(array_reverse($jwk, true)),
        );

        $unsafeJwk = ['kty' => 'EC', 'crv' => 'P-256', 'x' => 'a"b', 'y' => 'c\\d'];
        $expectedJson = json_encode(['crv' => 'P-256', 'kty' => 'EC', 'x' => 'a"b', 'y' => 'c\\d'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $expected = Base64Url::encode(hash('sha256', $expectedJson, true));
        self::assertSame($expected, DpopKeyThumbprint::fromJwk($unsafeJwk));
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $claims
     */
    private function rawDpop(array $header, array $claims): string
    {
        $headerSegment = Base64Url::encode(json_encode($header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $payloadSegment = Base64Url::encode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $headerSegment . '.' . $payloadSegment . '.' . Base64Url::encode('signature');
    }
}
