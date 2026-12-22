<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;
use Renesans\OAuth2\Client\OAuth2ClientOptions;

final class OAuth2ClientOptionsTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    private function validOptions(array $overrides = []): OAuth2ClientOptions
    {
        $value = static fn (string $key, mixed $default): mixed => array_key_exists($key, $overrides)
            ? $overrides[$key]
            : $default;

        return new OAuth2ClientOptions(
            clientId: (string) $value('clientId', 'client-id'),
            clientSecret: $value('clientSecret', 'secret'),
            redirectUri: $value('redirectUri', 'https://app.example.com/callback'),
            authorizationEndpoint: (string) $value('authorizationEndpoint', 'https://idp.example.com/authorize'),
            tokenEndpoint: (string) $value('tokenEndpoint', 'https://idp.example.com/token'),
            revocationEndpoint: $value('revocationEndpoint', null),
            introspectionEndpoint: $value('introspectionEndpoint', null),
            scopes: $value('scopes', ['openid', 'profile']),
            tokenEndpointAuthMethod: $value('tokenEndpointAuthMethod', null),
            defaultHeaders: $value('defaultHeaders', []),
            leeway: (int) $value('leeway', 30),
            clock: $value('clock', null),
        );
    }

    public function testDefaultsForConfidentialClient(): void
    {
        $options = $this->validOptions();

        self::assertSame(OAuth2ClientOptions::AUTH_CLIENT_SECRET_BASIC, $options->tokenEndpointAuthMethod);
        self::assertSame(30, $options->leeway);
        self::assertSame(['openid', 'profile'], $options->scopes);
    }

    public function testPublicClientDefaultsToNone(): void
    {
        $options = $this->validOptions(['clientSecret' => null]);

        self::assertSame(OAuth2ClientOptions::AUTH_NONE, $options->tokenEndpointAuthMethod);
    }

    public function testPostMethodAccepted(): void
    {
        $options = $this->validOptions(['tokenEndpointAuthMethod' => 'client_secret_post']);

        self::assertSame(OAuth2ClientOptions::AUTH_CLIENT_SECRET_POST, $options->tokenEndpointAuthMethod);
    }

    public function testInvalidAuthMethodRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->validOptions(['tokenEndpointAuthMethod' => 'private_key_jwt']);
    }

    public function testSecretRequiredForBasic(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->validOptions(['clientSecret' => null, 'tokenEndpointAuthMethod' => 'client_secret_basic']);
    }

    public function testSecretRequiredForPost(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->validOptions(['clientSecret' => '', 'tokenEndpointAuthMethod' => 'client_secret_post']);
    }

    public function testEmptyClientIdRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->validOptions(['clientId' => '  ']);
    }

    public function testInvalidTokenEndpointRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->validOptions(['tokenEndpoint' => '/relative/token']);
    }

    public function testNonHttpAuthorizationEndpointRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->validOptions(['authorizationEndpoint' => 'ftp://idp.example.com/authorize']);
    }

    public function testInvalidRedirectUriRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->validOptions(['redirectUri' => 'not-a-url']);
    }

    public function testNullRedirectUriAllowed(): void
    {
        $options = $this->validOptions(['redirectUri' => null]);

        self::assertNull($options->redirectUri);
    }

    public function testInvalidRevocationEndpointRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->validOptions(['revocationEndpoint' => 'nope']);
    }

    public function testInvalidScopesRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->validOptions(['scopes' => ['openid', '']]);
    }

    public function testNegativeLeewayRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->validOptions(['leeway' => -1]);
    }

    public function testWithHelpersReturnNewInstances(): void
    {
        $options = $this->validOptions([
            'revocationEndpoint' => 'https://idp.example.com/revoke',
            'introspectionEndpoint' => 'https://idp.example.com/introspect',
        ]);

        $withScopes = $options->withScopes(['api']);
        self::assertSame(['api'], $withScopes->scopes);
        self::assertSame(['openid', 'profile'], $options->scopes);

        $withRedirect = $options->withRedirectUri(null);
        self::assertNull($withRedirect->redirectUri);

        $withLeeway = $options->withLeeway(5);
        self::assertSame(5, $withLeeway->leeway);

        $withMethod = $options->withTokenEndpointAuthMethod('client_secret_post');
        self::assertSame('client_secret_post', $withMethod->tokenEndpointAuthMethod);
        self::assertSame('https://idp.example.com/revoke', $withMethod->revocationEndpoint);
        self::assertSame('https://idp.example.com/introspect', $withMethod->introspectionEndpoint);
    }

    public function testClock(): void
    {
        $options = $this->validOptions(['clock' => static fn (): int => 1234]);

        self::assertSame(1234, $options->now());
        self::assertSame(1234, $options->withScopes(['a'])->now());
    }

    public function testDefaultClockUsesTime(): void
    {
        $options = $this->validOptions();

        self::assertGreaterThan(0, $options->now());
    }
}
