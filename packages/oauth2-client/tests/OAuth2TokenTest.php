<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\OAuth2Token;

final class OAuth2TokenTest extends TestCase
{
    public function testExpiryAndLeeway(): void
    {
        $token = new OAuth2Token('access', expiresAt: 1000);

        self::assertFalse($token->isExpired(900, 0));
        self::assertTrue($token->isExpired(1000, 0));
        self::assertTrue($token->isExpired(970, 30));
        self::assertFalse($token->isExpired(969, 30));
        self::assertSame(100, $token->getExpiresIn(900));
        self::assertSame(0, $token->getExpiresIn(1100));
    }

    public function testTokenWithoutExpiryNeverExpires(): void
    {
        $token = new OAuth2Token('access');

        self::assertFalse($token->isExpired(9999999999));
        self::assertNull($token->getExpiresIn(100));
        self::assertSame([], $token->scopes);
        self::assertFalse($token->hasRefreshToken());
    }

    public function testFromResponseParsesFields(): void
    {
        $token = OAuth2Token::fromResponse([
            'access_token' => 'abc',
            'token_type' => 'Bearer',
            'refresh_token' => 'ref',
            'expires_in' => 3600,
            'scope' => 'openid profile  email',
        ], 100);

        self::assertSame('abc', $token->accessToken);
        self::assertSame('Bearer', $token->tokenType);
        self::assertSame('ref', $token->refreshToken);
        self::assertSame(3700, $token->expiresAt);
        self::assertSame(['openid', 'profile', 'email'], $token->scopes);
        self::assertTrue($token->hasRefreshToken());
        self::assertNotNull($token->rawResponse);
        self::assertSame('abc', $token->rawResponse['access_token']);
    }

    public function testFromResponseUsesFallbackScopesAndDefaults(): void
    {
        $token = OAuth2Token::fromResponse(['access_token' => 'abc'], 50, ['api:read']);

        self::assertSame('Bearer', $token->tokenType);
        self::assertNull($token->refreshToken);
        self::assertSame(['api:read'], $token->scopes);
        self::assertNull($token->expiresAt);
    }

    public function testFromResponseRejectsMissingAccessToken(): void
    {
        $this->expectException(OAuth2ClientException::class);
        OAuth2Token::fromResponse(['token_type' => 'Bearer']);
    }

    public function testEmptyAccessTokenRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new OAuth2Token('');
    }

    public function testInvalidScopesRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new OAuth2Token('abc', scopes: ['']);
    }

    public function testWithHelpers(): void
    {
        $token = new OAuth2Token('a', 'Bearer', 'r', 100, ['s'], ['raw' => true]);

        $withAccess = $token->withAccessToken('b', 200);
        self::assertSame('b', $withAccess->accessToken);
        self::assertSame('r', $withAccess->refreshToken);
        self::assertSame(200, $withAccess->expiresAt);

        $withRefresh = $token->withRefreshToken('r2');
        self::assertSame('r2', $withRefresh->refreshToken);

        $withScopes = $token->withScopes(['x', 'y']);
        self::assertSame(['x', 'y'], $withScopes->scopes);

        $withTokens = $token->withTokens('c', null, 300);
        self::assertSame('c', $withTokens->accessToken);
        self::assertSame('r', $withTokens->refreshToken);
        self::assertSame(300, $withTokens->expiresAt);
    }

    public function testToArray(): void
    {
        $token = new OAuth2Token('a', 'Bearer', 'r', 100, ['s']);

        self::assertSame([
            'access_token' => 'a',
            'token_type' => 'Bearer',
            'refresh_token' => 'r',
            'expires_at' => 100,
            'scopes' => ['s'],
        ], $token->toArray());
    }
}
