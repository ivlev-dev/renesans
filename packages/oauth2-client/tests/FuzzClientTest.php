<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use ErrorException;
use PHPUnit\Framework\TestCase;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\AuthorizationRequest;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\JarmResponse;
use Renesans\OAuth2\Client\OAuth2ClientOptions;
use Renesans\OAuth2\Client\OAuth2Token;
use Renesans\OAuth2\Client\Pkce;
use Renesans\OAuth2\Client\Tests\Support\FakeHttpClient;

final class FuzzClientTest extends TestCase
{
    public function testDeterministicFuzzOfClientParsers(): void
    {
        mt_srand(777);
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $this->fuzzBase64AndPkce();
            $this->fuzzTokenResponse();
            $this->fuzzJarm();
            $this->fuzzDpopAndAuthorizationUrl();
        } finally {
            restore_error_handler();
        }
    }

    private function random(int $length): string
    {
        $alphabet = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-=_+/\\\"\0\n %[]{}";
        $result = '';

        for ($i = 0; $i < $length; $i++) {
            $result .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
        }

        return $result;
    }

    private function fuzzBase64AndPkce(): void
    {
        for ($i = 0; $i < 500; $i++) {
            $input = $this->random(mt_rand(0, 100));
            try {
                $decoded = Pkce::base64UrlDecode($input);
                self::assertIsString($decoded);
                self::assertSame($decoded, Pkce::base64UrlDecode(Pkce::base64UrlEncode($decoded)));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            try {
                Pkce::challengeS256($input);
                self::assertNotSame('', $input);
            } catch (\InvalidArgumentException) {
                self::assertSame('', $input);
            }

            try {
                Pkce::challengePlain($input);
                self::assertNotSame('', $input);
            } catch (\InvalidArgumentException) {
                self::assertSame('', $input);
            }
        }

        foreach ([0, 31, 32, 33, 64] as $bytes) {
            try {
                $verifier = Pkce::generateVerifier($bytes);
                self::assertGreaterThanOrEqual(32, $bytes);
                self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43,}$/', $verifier);
            } catch (\InvalidArgumentException) {
                self::assertLessThan(32, $bytes);
            }
        }
    }

    private function fuzzTokenResponse(): void
    {
        $values = [null, true, false, 0, -1, 1.5, '', 'token', [], ['a'], ['a' => null], "\0", str_repeat('a', 2000)];

        for ($i = 0; $i < 500; $i++) {
            $data = [];
            $keys = ['access_token', 'token_type', 'refresh_token', 'expires_in', 'scope', 'extra'];
            foreach ($keys as $key) {
                if (mt_rand(0, 2) !== 0) {
                    $data[$key] = $values[mt_rand(0, count($values) - 1)];
                }
            }

            try {
                $token = OAuth2Token::fromResponse($data, 1000, ['fallback']);
                self::assertStringNotContainsString("\0", $token->accessToken);
                self::assertIsString($token->rawResponse['access_token'] ?? '');
            } catch (OAuth2ClientException|\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $token = OAuth2Token::fromResponse([
            'access_token' => 'a',
            'token_type' => 'DPoP',
            'expires_in' => '3600',
            'scope' => "read\twrite",
        ], 1000);
        self::assertSame('DPoP', $token->tokenType);
        self::assertSame(4600, $token->expiresAt);
        self::assertSame(['read', 'write'], $token->scopes);
    }

    private function fuzzJarm(): void
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($resource);
        $pem = '';
        self::assertTrue(openssl_pkey_export($resource, $pem));
        $key = new RsaKey($pem, 'k1', Algorithm::RS256);
        $keys = new KeySet([$key]);
        $now = 1700000000;
        $manager = new JwtManager($keys, new JwtOptions(algorithm: Algorithm::RS256, clock: static fn (): int => $now));
        $valid = $manager->issue([
            'iss' => 'https://idp.example.com',
            'aud' => 'client-id',
            'exp' => $now + 300,
            'iat' => $now,
            'code' => 'code-1',
            'state' => 'state-1',
        ]);

        for ($i = 0; $i < 200; $i++) {
            $candidate = $this->random(mt_rand(0, 120), '');
            $mutated = $valid;
            if (mt_rand(0, 1) === 0) {
                $position = mt_rand(0, strlen($mutated) - 1);
                $mutated[$position] = chr(mt_rand(0, 255));
            }
            try {
                JarmResponse::verify($mutated, $keys, 'https://idp.example.com', 'client-id', $now);
            } catch (OAuth2ClientException) {
                self::addToAssertionCount(1);
            } catch (\Throwable $throwable) {
                self::fail('Unexpected JARM exception: ' . $throwable::class);
            }

            try {
                JarmResponse::verify(substr($candidate, 0, 10), $keys, 'https://idp.example.com', 'client-id', $now);
                self::fail('Random JARM accepted');
            } catch (OAuth2ClientException) {
                self::addToAssertionCount(1);
            }
        }

        $noneHeader = Base64Url::encode('{"alg":"none","typ":"JWT"}');
        $payload = Base64Url::encode('{"iss":"https://idp.example.com","aud":"client-id","exp":' . ($now + 300) . ',"code":"c"}');
        try {
            JarmResponse::verify($noneHeader . '.' . $payload . '.', $keys, 'https://idp.example.com', 'client-id', $now);
            self::fail('alg=none accepted');
        } catch (OAuth2ClientException) {
            self::addToAssertionCount(1);
        }
    }

    private function fuzzDpopAndAuthorizationUrl(): void
    {
        $resource = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertNotFalse($resource);
        $pem = '';
        self::assertTrue(openssl_pkey_export($resource, $pem));
        $builder = new DpopProofBuilder(new EcKey($pem));
        $urls = [
            '',
            'not-a-url',
            'ftp://example.com/resource',
            'https://example.com/path?query=1#frag',
            'https://example.com:443/path',
            'https://example.com:8443/path',
            'https://user:pass@example.com/path',
            'https://[' . str_repeat('a', 100) . ']/',
            'http://example.com',
        ];
        for ($i = 0; $i < 100; $i++) {
            $urls[] = $this->random(mt_rand(0, 80));
        }
        foreach ($urls as $url) {
            try {
                $proof = $builder->build('GET', $url, 'access-token');
                self::assertCount(3, explode('.', $proof));
            } catch (InvalidConfigurationException) {
                self::assertNull(DpopProofBuilder::normalizeHtu($url));
            }
        }

        $base = [
            'clientId' => 'client',
            'clientSecret' => 'secret',
            'redirectUri' => 'https://app.example/callback',
            'authorizationEndpoint' => 'https://idp.example.com/authorize',
            'tokenEndpoint' => 'https://idp.example.com/token',
        ];
        foreach (['', 'not-a-url', 'ftp://x/y', 'javascript:alert(1)', 'https://'] as $url) {
            try {
                new OAuth2ClientOptions(...array_merge($base, ['authorizationEndpoint' => $url]));
                self::fail('Invalid endpoint accepted');
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }
        }

        $options = new OAuth2ClientOptions(...$base);
        $extra = [
            'prompt' => 'consent',
            'response_type' => 'token',
            'client_id' => 'evil',
            'nested' => ['x'],
            '' => 'invalid',
        ];
        try {
            AuthorizationRequest::buildAuthorizationUrl($options, state: 's', extraParams: $extra);
            self::fail('Nested extra parameter accepted');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        $request = AuthorizationRequest::buildAuthorizationUrl($options, state: 's', extraParams: [
            'prompt' => 'consent',
            'response_type' => 'token',
            'client_id' => 'evil',
            'max_age' => 60,
            'ignored' => null,
        ]);
        $params = FakeHttpClient::queryParams($request->url);
        self::assertSame('code', $params['response_type']);
        self::assertSame('consent', $params['prompt']);
        self::assertSame('client', $params['client_id']);
        self::assertSame('60', $params['max_age']);
    }
}
