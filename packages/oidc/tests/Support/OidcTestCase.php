<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Support;

use Closure;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\EdDsaKey;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\Oidc\Client\OidcOptions;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Provider\JwkExporter;
use Renesans\Oidc\Provider\OidcProviderOptions;
use Renesans\Oidc\Provider\UserInfoProviderInterface;

abstract class OidcTestCase extends TestCase
{
    protected int $now = 1_700_000_000;

    private static ?string $rsaPem = null;

    private static ?string $ecPem = null;

    protected function clock(): Closure
    {
        return function (): int {
            return $this->now;
        };
    }

    protected function rsaKey(string $kid = 'rsa-1', ?Algorithm $algorithm = Algorithm::RS256): RsaKey
    {
        return $this->rsaKeyWithKid($kid, $algorithm);
    }

    protected function rsaKeyWithKid(?string $kid, ?Algorithm $algorithm = Algorithm::RS256): RsaKey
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

        return new RsaKey($pem, $kid, $algorithm);
    }

    protected function ecKey(string $kid = 'ec-1', ?Algorithm $algorithm = Algorithm::ES256): EcKey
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

        return new EcKey($pem, $kid, $algorithm);
    }

    protected function edKey(string $kid = 'ed-1', ?Algorithm $algorithm = Algorithm::EdDSA): EdDsaKey
    {
        return EdDsaKey::fromSeed(str_pad(substr($kid, 0, 32), 32, "\x07"), $kid, $algorithm);
    }


    protected function newRsaKey(string $kid = 'rsa-other', ?Algorithm $algorithm = Algorithm::RS256): RsaKey
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($resource);
        $pem = '';
        self::assertTrue(openssl_pkey_export($resource, $pem));

        return new RsaKey($pem, $kid, $algorithm);
    }

    protected function leftHalfHash(Algorithm $algorithm, string $value): string
    {
        $digest = hash($algorithm->hashAlgorithm(), $value, true);

        return Base64Url::encode(substr($digest, 0, intdiv(strlen($digest), 2)));
    }

    /**
     * @return array{keys: list<array<string, mixed>>}
     */
    protected function jwksFor(KeyInterface ...$keys): array
    {
        return JwkExporter::exportKeys(new KeySet($keys));
    }

    protected function jwtManager(KeyInterface $key, ?Algorithm $algorithm = null): JwtManager
    {
        $resolved = $algorithm ?? $key->algorithm() ?? Algorithm::HS256;

        return new JwtManager(
            new KeySet([$key]),
            new JwtOptions(algorithm: $resolved, typ: 'JWT', clock: $this->clock()),
        );
    }

    /**
     * @param array<string, mixed> $claims
     */
    protected function idToken(KeyInterface $key, array $claims, ?Algorithm $algorithm = null): string
    {
        $resolved = $algorithm ?? $key->algorithm() ?? Algorithm::RS256;

        return $this->jwtManager($key, $resolved)->issue($claims, algorithm: $resolved->value);
    }

    /**
     * @param array<string, mixed>|string $body
     * @param array<string, string> $headers
     */
    protected function jsonResponse(array|string $body, int $status = 200, array $headers = []): Response
    {
        $encoded = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return new Response($status, $headers + ['Content-Type' => 'application/json'], $encoded);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function providerMetadata(array $overrides = []): ProviderMetadata
    {
        $issuer = array_key_exists('issuer', $overrides) && is_string($overrides['issuer'])
            ? rtrim($overrides['issuer'], '/')
            : 'https://op.example.com';
        $data = array_merge([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'jwks_uri' => $issuer . '/jwks',
            'userinfo_endpoint' => $issuer . '/userinfo',
            'revocation_endpoint' => $issuer . '/revoke',
            'introspection_endpoint' => $issuer . '/introspect',
            'end_session_endpoint' => $issuer . '/logout',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256', 'ES256', 'EdDSA'],
            'scopes_supported' => ['openid', 'profile', 'email'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'code_challenge_methods_supported' => ['S256', 'plain'],
            'claims_supported' => ['sub', 'iss', 'aud', 'exp', 'iat', 'name', 'email'],
        ], $overrides);

        return ProviderMetadata::fromArray($data, $issuer);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function oidcOptions(array $overrides = []): OidcOptions
    {
        $defaults = [
            'issuer' => 'https://op.example.com',
            'clientId' => 'client-1',
            'clientSecret' => 'client-secret',
            'redirectUri' => 'https://client.example/callback',
            'clock' => $this->clock(),
        ];

        return new OidcOptions(...array_merge($defaults, $overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function providerOptions(
        ?KeyInterface $key = null,
        ?UserInfoProviderInterface $userInfoProvider = null,
        array $overrides = [],
    ): OidcProviderOptions {
        $key ??= $this->rsaKey();
        $algorithm = $key->algorithm() ?? Algorithm::RS256;
        $defaults = [
            'issuer' => 'https://op.example.com',
            'idTokenManager' => $this->jwtManager($key, $algorithm),
            'userInfoProvider' => $userInfoProvider ?? new \Renesans\Oidc\Provider\InMemoryUserInfoProvider([
                'user-1' => ['name' => 'Alice', 'email' => 'alice@example.com'],
            ]),
            'jwksKeys' => new KeySet([$key]),
            'signingAlgorithm' => $algorithm->value,
            'clock' => $this->clock(),
        ];

        return new OidcProviderOptions(...array_merge($defaults, $overrides));
    }
}
