<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use ErrorException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\JwtValidationOptions;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Jwt\Key\JwkSet;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Dpop\DpopException;
use Renesans\OAuth2\Server\Dpop\DpopProof;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\Security\Pkce;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryPushedAuthorizationRequestStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Support\FormParser;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;

final class FuzzSecurityTest extends OAuthTestCase
{
    private static ?string $rsaPem = null;

    private function rsaKey(): RsaKey
    {
        if (self::$rsaPem === null) {
            $resource = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            self::assertNotFalse($resource);
            $pem = '';
            self::assertTrue(openssl_pkey_export($resource, $pem));
            self::$rsaPem = $pem;
        }

        return new RsaKey(self::$rsaPem, 'rsa-1', Algorithm::RS256);
    }

    private function randomString(int $length, string $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789[]{}%&=+;/\\"\'\0\n\r\t -_.~'): string
    {
        $result = '';

        for ($i = 0; $i < $length; $i++) {
            $result .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function authServer(): array
    {
        $options = new ServerOptions(
            issuer: 'https://auth.example.com',
            clock: $this->clock(),
            allowedScopes: ['openid', 'profile', 'read'],
        );
        $clients = new InMemoryClientStore();
        $clients->addClient(Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback'],
            ['openid', 'profile', 'read'],
            ['authorization_code', 'refresh_token'],
            'Web App',
        ));
        $server = new OAuth2Server(
            $clients,
            new InMemoryAuthorizationCodeStore($this->clock()),
            new InMemoryAccessTokenStore($this->clock()),
            new InMemoryRefreshTokenStore($this->clock()),
            $options,
            new InMemoryPushedAuthorizationRequestStore($this->clock()),
        );
        $auth = $server->authorizationEndpointWithDecision(
            fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-1'),
        );

        return ['auth' => $auth];
    }

    #[Test]
    public function deterministicFuzzParsersNeverEmitWarningsOrUnexpectedErrors(): void
    {
        mt_srand(20261218);
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $this->fuzzFormAndQueryParsing();
            $this->fuzzBase64UrlAndPkce();
            $this->fuzzJwtAndJwksParsing();
            $this->fuzzDpopAndRequestObjectParsing();
            $this->fuzzAuthorizationEndpoint();
        } finally {
            restore_error_handler();
        }
    }

    private function fuzzFormAndQueryParsing(): void
    {
        $contentTypes = [
            'application/x-www-form-urlencoded',
            'application/x-www-form-urlencoded; charset=UTF-8',
            'application/json',
            str_repeat('a', 4096),
            "application/x-www-form-urlencoded\0",
            '',
        ];

        for ($i = 0; $i < 500; $i++) {
            $raw = $this->randomString(mt_rand(0, 300));
            $contentType = $contentTypes[mt_rand(0, count($contentTypes) - 1)];
            $request = new ServerRequest(
                mt_rand(0, 4) === 0 ? 'GET' : 'POST',
                'https://auth.example.com/token',
                ['Content-Type' => $contentType],
                $raw,
            );

            try {
                $parsed = FormParser::parseBody($request);
                foreach ($parsed as $name => $value) {
                    self::assertIsString((string) $name);
                    self::assertIsString($value);
                }
            } catch (InvalidRequestException) {
                self::addToAssertionCount(1);
            }

            $query = new ServerRequest('GET', 'https://auth.example.com/authorize?' . $raw);
            try {
                $parsed = FormParser::parseQuery($query);
                foreach ($parsed as $name => $value) {
                    self::assertIsString((string) $name);
                    self::assertIsString($value);
                }
            } catch (InvalidRequestException) {
                self::addToAssertionCount(1);
            } catch (\Throwable $throwable) {
                self::fail('Unexpected query fuzz exception: ' . $throwable::class);
            }
        }
    }

    private function fuzzBase64UrlAndPkce(): void
    {
        $now = 0;
        for ($i = 0; $i < 400; $i++) {
            $input = $this->randomString(mt_rand(0, 80));
            try {
                $decoded = Base64Url::decode($input);
                self::assertIsString($decoded);
            } catch (JwtException) {
                $now++;
            }

            try {
                Pkce::challengeFromVerifier($input, mt_rand(0, 1) === 0 ? 'S256' : 'plain');
                self::assertTrue(Pkce::isValidVerifier($input));
            } catch (\InvalidArgumentException) {
                self::assertFalse(Pkce::isValidVerifier($input));
            }

            $method = ['S256', 'plain', 's256', '', $this->randomString(mt_rand(1, 5))][mt_rand(0, 4)];
            self::assertIsBool(Pkce::verify($input, $this->randomString(mt_rand(0, 64)), $method));
            self::assertIsBool(Pkce::isValidVerifier($input));
            self::assertIsBool(Pkce::isValidMethod($method));
        }

        foreach ([0, 1, 42, 43, 128, 129, 1000] as $length) {
            $verifier = str_repeat('a', $length);
            self::assertSame($length >= 43 && $length <= 128, Pkce::isValidVerifier($verifier));
        }
        self::assertFalse(Pkce::verify(str_repeat('a', 43), str_repeat('b', 43), 'S256'));
        self::assertTrue(Pkce::verify(str_repeat('a', 43), Pkce::challengeFromVerifier(str_repeat('a', 43)), 'S256'));
    }

    private function fuzzJwtAndJwksParsing(): void
    {
        $key = $this->rsaKey();
        $manager = new JwtManager(
            new KeySet([$key]),
            new JwtOptions(clock: $this->clock(), issuer: 'https://auth.example.com', algorithm: Algorithm::RS256),
        );

        for ($i = 0; $i < 350; $i++) {
            $input = $this->randomString(mt_rand(0, 160));
            try {
                $manager->decodeUnverified($input);
                self::fail('Random input unexpectedly decoded as JWT');
            } catch (JwtException) {
                self::addToAssertionCount(1);
            }

            try {
                $manager->validate($input, new JwtValidationOptions(validateIat: false));
                self::fail('Random input unexpectedly validated');
            } catch (JwtException) {
                self::addToAssertionCount(1);
            }
        }

        $valid = $manager->issue([
            'iss' => 'https://auth.example.com',
            'sub' => 'user-1',
            'exp' => $this->now + 300,
            'iat' => $this->now,
        ]);
        $segments = explode('.', $valid);
        $mutations = [
            '',
            '.',
            '..',
            '...',
            $valid . '.',
            $segments[0],
            $segments[0] . '.' . $segments[1],
            'x' . substr($valid, 1),
            substr($valid, 0, -1),
            $segments[0] . '.' . $segments[1] . '.' . Base64Url::encode('x'),
            str_repeat('A', 100000) . '.' . $segments[1] . '.' . $segments[2],
        ];
        for ($i = 0; $i < 200; $i++) {
            $mutated = $mutations[mt_rand(0, count($mutations) - 1)];
            $position = mt_rand(0, max(0, strlen($mutated) - 1));
            if ($mutated !== '') {
                $mutated[$position] = chr(mt_rand(0, 255));
            }
            try {
                $manager->validate($mutated, new JwtValidationOptions(validateIat: false));
            } catch (JwtException) {
                self::addToAssertionCount(1);
            } catch (\Throwable $throwable) {
                self::fail('Unexpected exception type: ' . $throwable::class . ': ' . $throwable->getMessage());
            }
        }

        $algNone = Base64Url::encode('{"alg":"none","typ":"JWT"}') . '.' . $segments[1] . '.';
        try {
            $manager->validate($algNone);
            self::fail('alg=none accepted');
        } catch (JwtException) {
            self::addToAssertionCount(1);
        }

        $hmacConfused = new JwtManager(
            new HmacKey('hmac-confusion-secret-0123456789abcdef'),
            new JwtOptions(algorithm: Algorithm::HS256, clock: $this->clock()),
        )->issue(['sub' => 'user-1', 'exp' => $this->now + 300]);
        try {
            $manager->validate($hmacConfused);
            self::fail('HMAC confusion accepted');
        } catch (JwtException) {
            self::addToAssertionCount(1);
        }

        $duplicate = Base64Url::encode('{"alg":"RS256","alg":"RS256","typ":"JWT"}') . '.' . $segments[1] . '.' . $segments[2];
        try {
            $manager->decodeUnverified($duplicate);
            self::addToAssertionCount(1);
        } catch (JwtException) {
            self::addToAssertionCount(1);
        }

        foreach (['[]', '{}', '{"keys":[]}'] as $emptyJwks) {
            self::assertSame(0, count(JwkSet::fromJson($emptyJwks)->keys()));
        }

        $invalidJwks = [
            '',
            'null',
            '{"keys":null}',
            '{"keys":[null]}',
            '{"keys":[{"kty":"unknown"}]}',
            '{"keys":[{"kty":"RSA"}]}',
            '{"keys":[{"kty":"RSA","n":"!!!","e":"AQAB"}]}',
            '{"keys":[{"kty":"EC","crv":"P-256","x":"AA","y":"AA"}]}',
            '{"keys":[{"kty":"OKP","crv":"Ed25519","x":"AA"}]}',
            '{"keys":[{"kty":"oct","k":"AA"}]}',
            '{"keys":[{"kty":"RSA","n":"AQ","e":"AQ","d":"AQ"}]}',
            str_repeat('{', 1000),
            '{"keys":' . str_repeat('[', 200) . str_repeat(']', 200) . '}',
        ];
        for ($i = 0; $i < 200; $i++) {
            $invalidJwks[] = $this->randomString(mt_rand(0, 120));
        }
        foreach ($invalidJwks as $jwks) {
            try {
                JwkSet::fromJson($jwks);
                self::fail('Invalid JWKS accepted: ' . substr($jwks, 0, 30));
            } catch (JwtException) {
                self::addToAssertionCount(1);
            } catch (\Throwable $throwable) {
                self::fail('Unexpected JWKS exception type: ' . $throwable::class);
            }
        }
    }

    private function fuzzDpopAndRequestObjectParsing(): void
    {
        $builder = new DpopProofBuilder($this->rsaKey(), Algorithm::RS256);
        $validProof = $builder->build('POST', 'https://auth.example.com/token', now: $this->now);
        $proofs = [$validProof];
        for ($i = 0; $i < 250; $i++) {
            $random = $this->randomString(mt_rand(0, 200));
            $proofs[] = $random;
            if ($validProof !== '') {
                $index = mt_rand(0, strlen($validProof) - 1);
                $mutated = $validProof;
                $mutated[$index] = chr(mt_rand(0, 255));
                $proofs[] = $mutated;
            }
        }

        foreach ($proofs as $proof) {
            try {
                DpopProof::verify($proof, 'POST', 'https://auth.example.com/token', $this->now, 300);
                self::assertSame($validProof, $proof);
            } catch (DpopException) {
                self::addToAssertionCount(200);
            } catch (\Throwable $throwable) {
                self::fail('Unexpected DPoP exception type: ' . $throwable::class);
            }
        }

        $client = Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback'],
            ['openid'],
            ['authorization_code'],
            'Web App',
            'client_secret_basic',
            false,
            [['kty' => 'RSA', 'n' => 'AQ', 'e' => 'AQ']],
        );
        for ($i = 0; $i < 200; $i++) {
            $jwt = $this->randomString(mt_rand(0, 150), 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_.');
            try {
                \Renesans\OAuth2\Server\Authorization\RequestObjectValidator::validate(
                    $jwt,
                    $client,
                    'https://auth.example.com',
                    'https://auth.example.com/authorize',
                    $this->now,
                );
            } catch (InvalidRequestException) {
                self::addToAssertionCount(1);
            } catch (\Throwable $throwable) {
                self::fail('Unexpected request object exception type: ' . $throwable::class);
            }
        }
    }

    private function fuzzAuthorizationEndpoint(): void
    {
        $server = $this->authServer();
        $auth = $server['auth'];
        self::assertInstanceOf(AuthorizationEndpoint::class, $auth);

        $base = [
            'response_type' => 'code',
            'client_id' => 'web-app',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
            'state' => 'state-1',
        ];

        for ($i = 0; $i < 350; $i++) {
            $params = $base;
            $action = mt_rand(0, 5);
            if ($action === 0) {
                $params[array_rand($params)] = $this->randomString(mt_rand(0, 200));
            } elseif ($action === 1) {
                unset($params[array_rand($params)]);
            } elseif ($action === 2) {
                $params['request_uri'] = $this->randomString(mt_rand(0, 80));
            } elseif ($action === 3) {
                $params['request'] = $this->randomString(mt_rand(0, 80));
            } elseif ($action === 4) {
                $params['response_mode'] = $this->randomString(mt_rand(0, 20), 'abcdefghijklmnopqrstuvwxyz._');
            } else {
                $params['dpop_jkt'] = $this->randomString(mt_rand(0, 60));
            }

            $uri = 'https://auth.example.com/authorize?' . http_build_query($params);
            $response = $auth->handle(new ServerRequest('GET', $uri));
            self::assertInstanceOf(ResponseInterface::class, $response);
            self::assertGreaterThanOrEqual(200, $response->getStatusCode());
            self::assertLessThan(500, $response->getStatusCode());
        }

        $rawQueries = [
            '',
            '&&&',
            '%',
            'client_id[]=web-app',
            'client_id=web-app&redirect_uri=https://client.example/callback&redirect_uri=https://evil.example/cb',
            str_repeat('state=' . str_repeat('a', 2000) . '&', 20),
            "client_id=web-app\0&response_type=code",
            'scope=' . str_repeat('a', 20000),
        ];
        foreach ($rawQueries as $raw) {
            $response = $auth->handle(new ServerRequest('GET', 'https://auth.example.com/authorize?' . $raw));
            self::assertInstanceOf(ResponseInterface::class, $response);
            self::assertLessThan(500, $response->getStatusCode());
        }
    }

    #[Test]
    public function securityInvariantsProtectSecretsRedirectsAndSingleUseTokens(): void
    {
        [$server, $clients, $codes, $accessTokens, $refreshTokens, $options] = $this->createDefaults();
        $token = $server->tokenEndpoint();
        $auth = $server->authorizationEndpointWithDecision(
            fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-1'),
        );

        $invalidClient = $token->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
        ], 'service', 'wrong-super-secret'));
        self::assertSame(401, $invalidClient->getStatusCode());
        $invalidBody = (string) $invalidClient->getBody();
        self::assertStringNotContainsString('wrong-super-secret', $invalidBody);
        self::assertStringNotContainsString('service-secret', $invalidBody);
        self::assertStringNotContainsString('service-secret', $invalidClient->getHeaderLine('WWW-Authenticate'));

        foreach ([
            'https://client.example/callback?x=1',
            'https://client.example/callback/',
            'https://CLIENT.example/callback',
            'https://client.example/callback#frag',
            'https://client.example/callback%2F',
        ] as $redirectUri) {
            $response = $auth->handle(new ServerRequest('GET', 'https://auth.example.com/authorize?' . http_build_query([
                'response_type' => 'code',
                'client_id' => 'web-app',
                'redirect_uri' => $redirectUri,
                'scope' => 'openid',
            ])));
            self::assertSame(400, $response->getStatusCode());
            self::assertSame('', $response->getHeaderLine('Location'));
            self::assertSame('invalid_request', $this->decodeJson($response)['error']);
        }

        $codeResponse = $auth->handle(new ServerRequest('GET', 'https://auth.example.com/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => 'web-app',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
            'state' => 'single',
        ])));
        $query = [];
        parse_str((string) parse_url($codeResponse->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        self::assertIsString($query['code']);
        self::assertNull($codes->find($query['code']));
        self::assertNotNull($codes->find(TokenGenerator::hash($query['code'])));

        $exchange = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => 'https://client.example/callback',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $exchange->getStatusCode());
        $tokens = $this->decodeJson($exchange);
        self::assertIsString($tokens['access_token']);
        self::assertIsString($tokens['refresh_token']);

        $replay = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => 'https://client.example/callback',
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $replay->getStatusCode());
        self::assertStringNotContainsString($query['code'], (string) $replay->getBody());
        self::assertStringNotContainsString($tokens['access_token'], (string) $replay->getBody());

        $unknownRefresh = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => 'sensitive-unknown-refresh-token',
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $unknownRefresh->getStatusCode());
        self::assertStringNotContainsString('sensitive-unknown-refresh-token', (string) $unknownRefresh->getBody());

        self::assertNotNull($accessTokens->findByToken($tokens['access_token']));
        self::assertNotNull($refreshTokens->findByToken($tokens['refresh_token']));
        self::assertNull($accessTokens->findByToken($tokens['access_token'] . '-tampered'));
        self::assertSame(1, $codes->count());
    }

    #[Test]
    public function hugeAndDuplicateInputsAreHandledDeterministically(): void
    {
        $hugeHeader = 'application/x-www-form-urlencoded; ' . str_repeat('x=1;', 2000);
        $request = new ServerRequest(
            'POST',
            'https://auth.example.com/token',
            ['Content-Type' => $hugeHeader],
            'grant_type=client_credentials',
        );
        self::assertIsArray(FormParser::parseBody($request));

        $parsed = FormParser::parseBody(new ServerRequest(
            'POST',
            'https://auth.example.com/token',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            'grant_type=client_credentials&grant_type=authorization_code&a=1&a=2',
        ));
        self::assertSame('authorization_code', $parsed['grant_type']);
        self::assertSame('2', $parsed['a']);

        $nested = new ServerRequest(
            'POST',
            'https://auth.example.com/token',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            'a[]=1',
        );
        try {
            FormParser::parseBody($nested);
            self::fail('Nested form parameters accepted');
        } catch (InvalidRequestException) {
            self::addToAssertionCount(1);
        }

        $manager = new JwtManager(
            new KeySet([$this->rsaKey()]),
            new JwtOptions(algorithm: Algorithm::RS256, clock: $this->clock()),
        );
        $hugeJwt = $manager->issue([
            'sub' => 'user-1',
            'exp' => $this->now + 300,
            'long' => str_repeat('a', 50000),
        ]);
        $decoded = $manager->validate($hugeJwt);
        self::assertSame(50000, strlen((string) $decoded->getClaim('long')));

        $duplicateClaims = Base64Url::encode('{"alg":"RS256","typ":"JWT"}')
            . '.' . Base64Url::encode('{"sub":"first","sub":"second","exp":' . ($this->now + 300) . ',"iat":' . $this->now . '}')
            . '.' . Base64Url::encode('invalid');
        try {
            $manager->validate($duplicateClaims);
            self::fail('Duplicate claims with invalid signature accepted');
        } catch (JwtException) {
            self::addToAssertionCount(1);
        }
    }
}
