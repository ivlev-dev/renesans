<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\OAuth2\Server\Authorization\RequestObjectValidator;
use Renesans\OAuth2\Server\Dpop\DpopReplayStoreInterface;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Model\Client;

final class RequestObjectValidatorTest extends TestCase
{
    private const NOW = 1_700_000_000;

    private const LEEWAY = 300;

    private const ISSUER = 'https://auth.example.com';

    private const ENDPOINT = 'https://auth.example.com/authorize';

    private static ?string $pem = null;

    private static ?OpenSSLAsymmetricKey $privateKey = null;

    /** @var array<string, mixed>|null */
    private static ?array $jwk = null;

    /**
     * @return OpenSSLAsymmetricKey
     */
    private static function privateKey(): OpenSSLAsymmetricKey
    {
        if (self::$privateKey === null) {
            $resource = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            self::assertNotFalse($resource);
            $pem = '';
            self::assertTrue(openssl_pkey_export($resource, $pem));
            self::$pem = $pem;
            $private = openssl_pkey_get_private($pem);
            self::assertNotFalse($private);
            self::$privateKey = $private;
        }

        return self::$privateKey;
    }

    /**
     * @return array<string, mixed>
     */
    private static function jwk(): array
    {
        if (self::$jwk === null) {
            self::privateKey();
            self::assertIsString(self::$pem);
            $jwk = (new DpopProofBuilder(new RsaKey(self::$pem, 'client-key', Algorithm::RS256), Algorithm::RS256))->jwk();
            $jwk['kid'] = 'client-key';
            self::$jwk = $jwk;
        }

        return self::$jwk;
    }

    private static function client(): Client
    {
        return Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback'],
            ['openid', 'profile'],
            ['authorization_code'],
            'Web App',
            'client_secret_basic',
            false,
            [self::jwk()],
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function claims(array $overrides = []): array
    {
        return $overrides + [
            'iss' => 'web-app',
            'aud' => self::ENDPOINT,
            'client_id' => 'web-app',
            'exp' => self::NOW + 300,
            'iat' => self::NOW,
            'jti' => 'jti-1',
            'response_type' => 'code',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
            'state' => 'state-1',
            'nonce' => 'nonce-1',
        ];
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed>|string $claims
     */
    private static function token(array $header, array|string $claims, bool $sign = true): string
    {
        $headerSegment = Base64Url::encode(json_encode($header, JSON_THROW_ON_ERROR));
        $claimsSegment = Base64Url::encode(
            is_string($claims) ? $claims : json_encode($claims, JSON_THROW_ON_ERROR),
        );

        if (!$sign) {
            return $headerSegment . '.' . $claimsSegment . '.' . Base64Url::encode('signature');
        }

        $signature = '';
        self::assertTrue(openssl_sign(
            $headerSegment . '.' . $claimsSegment,
            $signature,
            self::privateKey(),
            OPENSSL_ALGO_SHA256,
        ));

        return $headerSegment . '.' . $claimsSegment . '.' . Base64Url::encode($signature);
    }

    /**
     * @param array<string, mixed> $claimsOverrides
     * @param array<string, mixed> $headerOverrides
     */
    private static function signedToken(array $claimsOverrides = [], array $headerOverrides = []): string
    {
        $header = $headerOverrides + [
            'alg' => 'RS256',
            'typ' => 'oauth-authz-req+jwt',
            'kid' => 'client-key',
        ];

        return self::token($header, self::claims($claimsOverrides));
    }

    private function assertInvalid(callable $validator, string $message): void
    {
        try {
            $validator();
            self::fail('Expected InvalidRequestException: ' . $message);
        } catch (InvalidRequestException $exception) {
            self::assertSame($message, $exception->getMessage());
            self::assertSame('invalid_request', $exception->getError());
            self::assertSame(400, $exception->getHttpStatus());
        }
    }

    private function assertInvalidContaining(callable $validator, string $needle): void
    {
        try {
            $validator();
            self::fail('Expected InvalidRequestException containing: ' . $needle);
        } catch (InvalidRequestException $exception) {
            self::assertStringContainsString($needle, $exception->getMessage());
            self::assertSame('invalid_request', $exception->getError());
        }
    }

    #[Test]
    public function validRequestObjectReturnsSupportedParameters(): void
    {
        $claims = self::claims([
            'aud' => ['https://auth.example.com/authorize/', 'https://auth.example.com/'],
            'max_age' => 600,
            'acr_values' => 'urn:acr:1',
            'login_hint' => 'user@example.com',
            'code_challenge' => 'challenge',
            'code_challenge_method' => 'S256',
            'prompt' => 'login',
            'response_mode' => 'query',
            'dpop_jkt' => 'thumbprint',
            'extra_claim' => 'ignored',
        ]);
        $token = self::token(['alg' => 'RS256', 'typ' => 'JWT'], $claims);

        $params = RequestObjectValidator::validate(
            $token,
            self::client(),
            self::ISSUER,
            self::ENDPOINT,
            self::NOW,
            self::LEEWAY,
        );

        self::assertSame(
            [
                'response_type' => 'code',
                'client_id' => 'web-app',
                'redirect_uri' => 'https://client.example/callback',
                'scope' => 'openid',
                'state' => 'state-1',
                'nonce' => 'nonce-1',
                'code_challenge' => 'challenge',
                'code_challenge_method' => 'S256',
                'prompt' => 'login',
                'response_mode' => 'query',
                'dpop_jkt' => 'thumbprint',
                'max_age' => '600',
                'acr_values' => 'urn:acr:1',
                'login_hint' => 'user@example.com',
            ],
            $params,
        );
    }

    #[Test]
    public function validRequestObjectSupportsIssuerAudienceAndNoOptionalClaims(): void
    {
        $claims = [
            'iss' => 'web-app',
            'aud' => 'https://auth.example.com',
            'client_id' => 'web-app',
            'exp' => self::NOW + 1,
            'iat' => self::NOW + self::LEEWAY,
            'nbf' => self::NOW + self::LEEWAY,
            'response_type' => 'code',
            'redirect_uri' => 'https://client.example/callback',
            'max_age' => '60',
        ];
        $token = self::token(['alg' => 'RS256'], $claims);

        $params = RequestObjectValidator::validate(
            $token,
            self::client(),
            self::ISSUER,
            self::ENDPOINT,
            self::NOW,
            self::LEEWAY,
        );

        self::assertSame('60', $params['max_age']);
        self::assertArrayNotHasKey('scope', $params);

        $endpointAudience = self::token(
            ['alg' => 'RS256'],
            self::claims(['aud' => self::ENDPOINT, 'max_age' => '60']),
        );
        $noIssuer = RequestObjectValidator::validate(
            $endpointAudience,
            self::client(),
            null,
            self::ENDPOINT,
            self::NOW,
            self::LEEWAY,
        );
        self::assertSame('code', $noIssuer['response_type']);
        self::assertSame('60', $noIssuer['max_age']);
    }

    #[Test]
    public function rejectsMalformedObjectPartsHeaderAndAlgorithm(): void
    {
        $client = self::client();
        $validate = static fn (string $token) => RequestObjectValidator::validate(
            $token,
            $client,
            self::ISSUER,
            self::ENDPOINT,
            self::NOW,
            self::LEEWAY,
        );

        foreach (['', 'a b.c.d', 'abc', 'a.b', 'a..c', '.b.c', 'a.b.'] as $token) {
            $this->assertInvalid(fn () => $validate($token), 'Invalid request object');
        }

        $badHeaderBase64 = '!!!.' . Base64Url::encode('{}') . '.' . Base64Url::encode('x');
        $this->assertInvalid(fn () => $validate($badHeaderBase64), 'Invalid request object header');

        $badHeaderJson = Base64Url::encode('{') . '.' . Base64Url::encode('{}') . '.' . Base64Url::encode('x');
        $this->assertInvalid(fn () => $validate($badHeaderJson), 'Invalid request object header');

        foreach (
            [
                Base64Url::encode('[]'),
                Base64Url::encode('"string"'),
                Base64Url::encode('null'),
                Base64Url::encode('{"0":"x","alg":"RS256"}'),
            ] as $encodedHeader
        ) {
            $token = $encodedHeader . '.' . Base64Url::encode('{}') . '.' . Base64Url::encode('x');
            $this->assertInvalid(fn () => $validate($token), 'Invalid request object header');
        }

        $typInvalid = self::token(['alg' => 'RS256', 'typ' => 123], self::claims(), false);
        $this->assertInvalid(fn () => $validate($typInvalid), 'Invalid request object typ');

        $typWrong = self::token(['alg' => 'RS256', 'typ' => 'not-a-request-object'], self::claims(), false);
        $this->assertInvalid(fn () => $validate($typWrong), 'Invalid request object typ');

        $algMissing = self::token(['typ' => 'jwt'], self::claims(), false);
        $this->assertInvalid(fn () => $validate($algMissing), 'Unsupported request object algorithm');

        $algInt = self::token(['alg' => 1], self::claims(), false);
        $this->assertInvalid(fn () => $validate($algInt), 'Unsupported request object algorithm');

        $algHmac = self::token(['alg' => 'HS256'], self::claims(), false);
        $this->assertInvalid(fn () => $validate($algHmac), 'Unsupported request object algorithm');
    }

    #[Test]
    public function rejectsMissingClientKeysInvalidJwksAndClientKeySetErrors(): void
    {
        $token = self::signedToken();
        $noKeys = Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback'],
            ['openid'],
            ['authorization_code'],
        );

        $this->assertInvalid(
            fn () => RequestObjectValidator::validate(
                $token,
                $noKeys,
                self::ISSUER,
                self::ENDPOINT,
                self::NOW,
                self::LEEWAY,
            ),
            'Client has no request object signing keys',
        );

        $invalidJwks = Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback'],
            ['openid'],
            ['authorization_code'],
            'Web App',
            'client_secret_basic',
            false,
            [['kty' => 'unsupported']],
        );

        $this->assertInvalidContaining(
            fn () => RequestObjectValidator::validate(
                $token,
                $invalidJwks,
                self::ISSUER,
                self::ENDPOINT,
                self::NOW,
                self::LEEWAY,
            ),
            'Request object validation failed: ',
        );
    }

    #[Test]
    public function rejectsInvalidClaimsSignatureEncodingAndPayloadType(): void
    {
        $client = self::client();
        $header = Base64Url::encode('{"alg":"RS256","kid":"client-key"}');

        try {
            Base64Url::decode('!!!');
            self::fail('Invalid base64 must fail');
        } catch (JwtException $exception) {
            $decodeMessage = $exception->getMessage();
        }

        $badClaimsBase64 = $header . '.!!!.' . Base64Url::encode('sig');
        $this->assertInvalid(
            fn () => RequestObjectValidator::validate(
                $badClaimsBase64,
                $client,
                self::ISSUER,
                self::ENDPOINT,
                self::NOW,
                self::LEEWAY,
            ),
            'Request object validation failed: ' . $decodeMessage,
        );

        $badClaimsJson = $header . '.' . Base64Url::encode('{') . '.' . Base64Url::encode('sig');
        $this->assertInvalidContaining(
            fn () => RequestObjectValidator::validate(
                $badClaimsJson,
                $client,
                self::ISSUER,
                self::ENDPOINT,
                self::NOW,
                self::LEEWAY,
            ),
            'Request object validation failed: Syntax error',
        );

        $badSignature = $header . '.' . Base64Url::encode('{}') . '.!!!';
        $this->assertInvalid(
            fn () => RequestObjectValidator::validate(
                $badSignature,
                $client,
                self::ISSUER,
                self::ENDPOINT,
                self::NOW,
                self::LEEWAY,
            ),
            'Request object validation failed: ' . $decodeMessage,
        );

        $scalarClaims = self::token(['alg' => 'RS256', 'kid' => 'client-key'], '123');
        $this->assertInvalid(
            fn () => RequestObjectValidator::validate(
                $scalarClaims,
                $client,
                self::ISSUER,
                self::ENDPOINT,
                self::NOW,
                self::LEEWAY,
            ),
            'Request object validation failed: Invalid JSON in token payload',
        );
    }

    #[Test]
    public function rejectsInvalidSignatureKidAndKeySelection(): void
    {
        $client = self::client();
        $validate = static fn (string $token) => RequestObjectValidator::validate(
            $token,
            $client,
            self::ISSUER,
            self::ENDPOINT,
            self::NOW,
            self::LEEWAY,
        );

        $otherResource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($otherResource);
        $otherPem = '';
        self::assertTrue(openssl_pkey_export($otherResource, $otherPem));
        $otherHeader = Base64Url::encode('{"alg":"RS256","kid":"client-key"}');
        $otherClaims = Base64Url::encode(json_encode(self::claims(), JSON_THROW_ON_ERROR));
        $signature = '';
        self::assertTrue(openssl_sign(
            $otherHeader . '.' . $otherClaims,
            $signature,
            $otherPem,
            OPENSSL_ALGO_SHA256,
        ));
        $wrongKeyToken = $otherHeader . '.' . $otherClaims . '.' . Base64Url::encode($signature);
        $this->assertInvalid(fn () => $validate($wrongKeyToken), 'Request object validation failed: Invalid token signature');

        $kidInt = self::signedToken([], ['kid' => 123]);
        $this->assertInvalid(
            fn () => $validate($kidInt),
            'Request object validation failed: Token header "kid" must be a string',
        );

        $unknownKid = self::signedToken([], ['kid' => 'missing-key']);
        $this->assertInvalidContaining(fn () => $validate($unknownKid), 'Request object validation failed: ');

        $parts = explode('.', self::signedToken());
        $signaturePart = $parts[2];
        $signaturePart[0] = $signaturePart[0] === 'A' ? 'B' : 'A';
        $tamperedSignature = $parts[0] . '.' . $parts[1] . '.' . $signaturePart;
        $this->assertInvalid(
            fn () => $validate($tamperedSignature),
            'Request object validation failed: Invalid token signature',
        );
    }

    #[Test]
    public function rejectsInvalidSubjectIssuerClientIdAndAudience(): void
    {
        $client = self::client();
        $validate = static fn (string $token) => RequestObjectValidator::validate(
            $token,
            $client,
            self::ISSUER,
            self::ENDPOINT,
            self::NOW,
            self::LEEWAY,
        );

        $cases = [
            [['sub' => 123], 'Request object validation failed: Claim "sub" must be a string'],
            [['iss' => null], 'Request object issuer does not match client_id'],
            [['iss' => 'other-client'], 'Request object issuer does not match client_id'],
            [['client_id' => null], 'Request object client_id does not match the authenticated client'],
            [['client_id' => 'other-client'], 'Request object client_id does not match the authenticated client'],
            [['aud' => null], 'Request object is missing a valid audience'],
            [['aud' => 12], 'Request object is missing a valid audience'],
            [['aud' => ['endpoint' => self::ENDPOINT]], 'Request object is missing a valid audience'],
            [['aud' => ['']], 'Request object audience must contain strings'],
            [['aud' => [123]], 'Request object audience must contain strings'],
            [['aud' => []], 'Request object audience is not the authorization server'],
            [['aud' => 'https://evil.example/authorize'], 'Request object audience is not the authorization server'],
        ];

        foreach ($cases as [$overrides, $message]) {
            $token = self::token(['alg' => 'RS256', 'kid' => 'client-key'], self::claims($overrides));
            $this->assertInvalid(fn () => $validate($token), $message);
        }
    }

    #[Test]
    public function rejectsInvalidLifetimeClaims(): void
    {
        $client = self::client();
        $validate = static fn (string $token) => RequestObjectValidator::validate(
            $token,
            $client,
            self::ISSUER,
            self::ENDPOINT,
            self::NOW,
            self::LEEWAY,
        );

        $cases = [
            [['exp' => null], 'Request object is missing a valid "exp" claim'],
            [['exp' => '1700000300'], 'Request object is missing a valid "exp" claim'],
            [['exp' => self::NOW - self::LEEWAY], 'Request object has expired'],
            [['iat' => 'now'], 'Request object "iat" must be an integer'],
            [['iat' => self::NOW + self::LEEWAY + 1], 'Request object was issued in the future'],
            [['nbf' => 1.5], 'Request object "nbf" must be an integer'],
            [['nbf' => self::NOW + self::LEEWAY + 1], 'Request object is not valid yet'],
        ];

        foreach ($cases as [$overrides, $message]) {
            $token = self::token(['alg' => 'RS256', 'kid' => 'client-key'], self::claims($overrides));
            $this->assertInvalid(fn () => $validate($token), $message);
        }
    }

    #[Test]
    public function rejectsForbiddenClaimsInvalidJtiAndReplay(): void
    {
        $client = self::client();
        $validate = static fn (string $token, ?DpopReplayStoreInterface $store = null) => RequestObjectValidator::validate(
            $token,
            $client,
            self::ISSUER,
            self::ENDPOINT,
            self::NOW,
            self::LEEWAY,
            $store,
        );

        foreach (
            [
                [['request' => 'nested'], 'Request object must not contain request or request_uri'],
                [['request_uri' => 'urn:test'], 'Request object must not contain request or request_uri'],
                [['jti' => 123], 'Request object "jti" must be a non-empty string'],
                [['jti' => ''], 'Request object "jti" must be a non-empty string'],
                [['jti' => '   '], 'Request object "jti" must be a non-empty string'],
            ] as [$overrides, $message]
        ) {
            $token = self::token(['alg' => 'RS256', 'kid' => 'client-key'], self::claims($overrides));
            $this->assertInvalid(fn () => $validate($token), $message);
        }

        $store = new class () implements DpopReplayStoreInterface {
            /** @var list<array{string, int}> */
            public array $consumed = [];

            public bool $allow = true;

            public function consume(string $jti, int $expiresAt): bool
            {
                $this->consumed[] = [$jti, $expiresAt];

                if (!$this->allow) {
                    return false;
                }

                $this->allow = false;

                return true;
            }

            public function purge(?int $now = null): void
            {
            }

            public function count(?int $now = null): int
            {
                return count($this->consumed);
            }
        };

        $token = self::signedToken();
        $params = $validate($token, $store);
        self::assertSame('code', $params['response_type']);
        self::assertSame([['jar:web-app:jti-1', self::NOW + 300 + self::LEEWAY]], $store->consumed);

        $this->assertInvalid(fn () => $validate($token, $store), 'Request object has already been used');

        $noJti = self::signedToken(['jti' => null]);
        $this->assertInvalid(fn () => $validate($noJti, $store), 'Request object is missing "jti"');
        $paramsNoJti = $validate($noJti);
        self::assertSame('code', $paramsNoJti['response_type']);
    }

    #[Test]
    public function enforcesRequestObjectLifetimeBoundary(): void
    {
        $client = self::client();
        $within = self::signedToken(['exp' => self::NOW + 300]);
        $tooLong = self::signedToken(['exp' => self::NOW + 301]);

        $params = RequestObjectValidator::validate(
            $within,
            $client,
            self::ISSUER,
            self::ENDPOINT,
            self::NOW,
            0,
            null,
            300,
        );
        self::assertSame('code', $params['response_type']);

        $this->assertInvalid(
            fn () => RequestObjectValidator::validate(
                $tooLong,
                $client,
                self::ISSUER,
                self::ENDPOINT,
                self::NOW,
                0,
                null,
                300,
            ),
            'Request object lifetime exceeds the allowed maximum',
        );
    }

    #[Test]
    public function rejectsInvalidParametersAndRequiresResponseTypeAndRedirectUri(): void
    {
        $client = self::client();
        $validate = static fn (string $token) => RequestObjectValidator::validate(
            $token,
            $client,
            self::ISSUER,
            self::ENDPOINT,
            self::NOW,
            self::LEEWAY,
        );

        $cases = [
            [['scope' => ['openid']], 'Request object parameter "scope" must be a string'],
            [['max_age' => 1.5], 'Request object parameter "max_age" must be a string'],
            [['max_age' => true], 'Request object parameter "max_age" must be a string'],
            [['response_type' => ''], 'Request object is missing response_type'],
            [['response_type' => null], 'Request object parameter "response_type" must be a string'],
            [['redirect_uri' => ''], 'Request object is missing redirect_uri'],
            [['redirect_uri' => null], 'Request object parameter "redirect_uri" must be a string'],
            [['state' => 1], 'Request object parameter "state" must be a string'],
        ];

        foreach ($cases as [$overrides, $message]) {
            $token = self::token(['alg' => 'RS256', 'kid' => 'client-key'], self::claims($overrides));
            $this->assertInvalid(fn () => $validate($token), $message);
        }

        foreach (
            [
                ['response_type', 'Request object is missing response_type'],
                ['redirect_uri', 'Request object is missing redirect_uri'],
            ] as [$missing, $message]
        ) {
            $claims = self::claims();
            unset($claims[$missing]);
            $token = self::token(['alg' => 'RS256', 'kid' => 'client-key'], $claims);
            $this->assertInvalid(fn () => $validate($token), $message);
        }
    }
}
