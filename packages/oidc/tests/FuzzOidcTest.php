<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests;

use ErrorException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\Response;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Key\KeySet;
use Renesans\Oidc\Client\IdTokenValidator;
use Renesans\Oidc\Client\JwksFetcher;
use Renesans\Oidc\Client\JwksProviderInterface;
use Renesans\Oidc\Client\OidcOptions;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Exception\DiscoveryException;
use Renesans\Oidc\Exception\InvalidConfigurationException;
use Renesans\Oidc\Exception\InvalidIdTokenException;
use Renesans\Oidc\Exception\JwksException;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class FuzzOidcTest extends OidcTestCase
{
    private function random(int $length, ?string $alphabet = null): string
    {
        $alphabet ??= "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_.:/[]{}%\\\" \0\n";
        $result = '';

        for ($i = 0; $i < $length; $i++) {
            $result .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
        }

        return $result;
    }

    #[Test]
    public function deterministicFuzzOfDiscoveryJwksOptionsAndIdTokenValidation(): void
    {
        mt_srand(424242);
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $this->fuzzProviderMetadata();
            $this->fuzzOidcOptions();
            $this->fuzzJwksFetcher();
            $this->fuzzIdTokenValidation();
        } finally {
            restore_error_handler();
        }
    }

    private function fuzzProviderMetadata(): void
    {
        $issuer = 'https://op.example.com';
        $valid = [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'jwks_uri' => $issuer . '/jwks',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ];
        $values = [null, true, false, 0, -1, [], ['code'], [null], [''], '', 'invalid-url', str_repeat('a', 2000), $issuer];

        for ($i = 0; $i < 500; $i++) {
            $data = $valid;
            $field = array_rand($data);
            if (mt_rand(0, 2) === 0) {
                unset($data[$field]);
            } else {
                $data[$field] = $values[mt_rand(0, count($values) - 1)];
            }
            if (mt_rand(0, 3) === 0) {
                $data['pushed_authorization_request_endpoint'] = $values[mt_rand(0, count($values) - 1)];
            }
            if (mt_rand(0, 3) === 0) {
                $data['request_parameter_supported'] = $values[mt_rand(0, count($values) - 1)];
            }

            try {
                $metadata = ProviderMetadata::fromArray($data, $issuer);
                self::assertNotSame('', $metadata->issuer);
            } catch (DiscoveryException) {
                self::addToAssertionCount(1);
            } catch (\Throwable $throwable) {
                self::fail('Unexpected metadata exception: ' . $throwable::class);
            }
        }


    }

    private function fuzzOidcOptions(): void
    {
        $urls = ['', 'not-a-url', 'ftp://x/y', 'https://', $this->random(50), 'https://op.example.com'];
        foreach ($urls as $url) {
            try {
                new OidcOptions(
                    issuer: $url,
                    clientId: 'client-1',
                    clientSecret: 'secret',
                    redirectUri: 'https://client.example/callback',
                );
                self::assertSame('https://op.example.com', $url);
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }

            try {
                new OidcOptions(
                    issuer: 'https://op.example.com',
                    clientId: 'client-1',
                    clientSecret: 'secret',
                    redirectUri: $url,
                );
                self::assertTrue($url !== '');
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }
        }

        foreach ([-1, 0, 1, 3600] as $ttl) {
            try {
                new OidcOptions(
                    issuer: 'https://op.example.com',
                    clientId: 'client-1',
                    clientSecret: 'secret',
                    redirectUri: 'https://client.example/callback',
                    discoveryTtlSeconds: $ttl,
                );
                self::assertGreaterThan(0, $ttl);
            } catch (InvalidConfigurationException) {
                self::assertLessThan(1, $ttl);
            }
        }
    }

    private function fuzzJwksFetcher(): void
    {
        $http = new FakeHttpClient();
        $fetcher = new JwksFetcher($http, $this->clock());
        $bodies = [
            '',
            'null',
            '[]',
            '{}',
            '{"keys":null}',
            '{"keys":[]}',
            '{"keys":[null]}',
            '{"keys":[{"kty":"RSA"}]}',
            '{"keys":[{"kty":"unknown"}]}',
            str_repeat('{', 500),
        ];
        for ($i = 0; $i < 100; $i++) {
            $bodies[] = $this->random(mt_rand(0, 120));
        }

        foreach ($bodies as $body) {
            $http->enqueue(new Response(200, ['Content-Type' => 'application/json'], $body));
            try {
                $keys = $fetcher->getKeys('https://op.example.com/jwks');
                self::assertInstanceOf(KeySet::class, $keys);
            } catch (JwksException) {
                self::addToAssertionCount(1);
            } catch (\Throwable $throwable) {
                self::fail('Unexpected JWKS exception: ' . $throwable::class);
            }
        }
    }

    private function fuzzIdTokenValidation(): void
    {
        $key = $this->rsaKey('rsa-1');
        $jwks = new class ($key) implements JwksProviderInterface {
            public function __construct(private readonly \Renesans\Jwt\Key\KeyInterface $key)
            {
            }

            public function getKeys(string $jwksUri, bool $forceRefresh = false): KeySet
            {
                return new KeySet([$this->key]);
            }

            public function clearCache(?string $jwksUri = null): void
            {
            }
        };
        $options = $this->oidcOptions();
        $metadata = $this->providerMetadata();
        $validator = new IdTokenValidator($options, $jwks, $this->clock());
        $valid = $this->idToken($key, [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'exp' => $this->now + 300,
            'iat' => $this->now,
        ]);

        for ($i = 0; $i < 400; $i++) {
            if ($i === 0) {
                $candidate = $valid;
            } elseif ($i % 3 === 0) {
                $candidate = $this->random(mt_rand(0, 150));
            } else {
                $candidate = $valid;
                $position = mt_rand(0, strlen($candidate) - 1);
                $candidate[$position] = chr(mt_rand(0, 255));
            }

            try {
                $claims = $validator->validate($candidate, $metadata);
                self::assertSame('user-1', $claims->getSubject());
            } catch (InvalidIdTokenException) {
                self::addToAssertionCount(1);
            } catch (\Throwable $throwable) {
                self::fail('Unexpected ID token exception: ' . $throwable::class);
            }
        }

        $algNone = Base64Url::encode('{"alg":"none","typ":"JWT"}')
            . '.' . Base64Url::encode('{"iss":"https://op.example.com","sub":"user-1","aud":"client-1","exp":' . ($this->now + 300) . ',"iat":' . $this->now . '}')
            . '.';
        try {
            $validator->validate($algNone, $metadata);
            self::fail('alg=none ID token accepted');
        } catch (InvalidIdTokenException) {
            self::addToAssertionCount(1);
        }
    }
}
