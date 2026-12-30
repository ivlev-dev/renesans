<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Token;

use Renesans\Jwt\Exception\JwtException;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;
use Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface;

final class TokenService
{
    public function __construct(
        private readonly AccessTokenStoreInterface $accessTokens,
        private readonly RefreshTokenStoreInterface $refreshTokens,
        private readonly ServerOptions $options = new ServerOptions(),
    ) {
    }

    public function options(): ServerOptions
    {
        return $this->options;
    }

    public function issueAccessToken(
        string $clientId,
        ?string $userId,
        ScopeSet $scopes,
        ?string $familyId = null,
        ?string $dpopJkt = null,
    ): IssuedAccessToken {
        $now = $this->options->now();
        $ttl = $this->options->accessTokenTtl;
        $expiresAt = $now + $ttl;
        $jti = $this->options->usesJwtAccessTokens() ? TokenGenerator::generateJti() : null;

        if ($this->options->jwtManager !== null) {
            $claims = [
                'sub' => $userId ?? $clientId,
                'client_id' => $clientId,
                'scope' => $scopes->toString(),
                'jti' => $jti,
                'iat' => $now,
                'nbf' => $now,
                'exp' => $expiresAt,
            ];

            if ($this->options->issuer !== null) {
                $claims['iss'] = $this->options->issuer;
                $claims['aud'] = $this->options->issuer;
            }

            if ($dpopJkt !== null && $dpopJkt !== '') {
                $claims['cnf'] = ['jkt' => $dpopJkt];
            }

            $raw = $this->options->jwtManager->issue($claims, algorithm: $this->options->jwtAlgorithm);
        } else {
            $raw = TokenGenerator::generate();
        }

        $tokenType = $dpopJkt !== null && $dpopJkt !== '' ? 'DPoP' : 'Bearer';

        $token = new AccessToken(
            tokenHash: TokenGenerator::hash($raw),
            clientId: $clientId,
            userId: $userId,
            scopes: $scopes,
            expiresAt: $expiresAt,
            createdAt: $now,
            tokenType: $tokenType,
            jti: $jti,
            familyId: $familyId,
            dpopJkt: $dpopJkt !== '' ? $dpopJkt : null,
        );

        $this->accessTokens->save($token);

        return new IssuedAccessToken($raw, $token, $ttl, $tokenType, $token->dpopJkt);
    }

    public function issueRefreshToken(
        string $clientId,
        ?string $userId,
        ScopeSet $scopes,
        ?string $familyId = null,
        ?string $parentTokenHash = null,
        ?string $dpopJkt = null,
        ?int $authTime = null,
    ): IssuedRefreshToken {
        $now = $this->options->now();
        $raw = TokenGenerator::generate();
        $tokenHash = TokenGenerator::hash($raw);

        $token = new RefreshToken(
            tokenHash: $tokenHash,
            clientId: $clientId,
            userId: $userId,
            scopes: $scopes,
            expiresAt: $now + $this->options->refreshTokenTtl,
            createdAt: $now,
            familyId: $familyId ?? $tokenHash,
            parentTokenHash: $parentTokenHash,
            dpopJkt: $dpopJkt !== '' ? $dpopJkt : null,
            authTime: $authTime,
        );

        $this->refreshTokens->save($token);

        return new IssuedRefreshToken($raw, $token);
    }

    public function resolveAccessToken(string $rawToken): ?AccessToken
    {
        if ($rawToken === '') {
            return null;
        }

        if ($this->options->jwtManager !== null) {
            try {
                $this->options->jwtManager->validate($rawToken);
            } catch (JwtException) {
                return null;
            }
        }

        return $this->accessTokens->findByHash(TokenGenerator::hash($rawToken));
    }

    public function revokeAccessToken(string $rawToken): void
    {
        $this->accessTokens->revokeByHash(TokenGenerator::hash($rawToken));
    }

    public function revokeRefreshToken(string $rawToken): void
    {
        $this->refreshTokens->revokeByHash(TokenGenerator::hash($rawToken));
    }

    public function revokeFamily(string $familyId): void
    {
        $this->refreshTokens->revokeFamily($familyId);
        $this->accessTokens->revokeFamily($familyId);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function issueIdTokenForAuthorizationCode(AuthorizationCode $code, string $accessToken, array $context = []): ?string
    {
        $provider = $this->options->idTokenProvider;

        if ($provider === null) {
            return null;
        }

        return $provider->issueForAuthorizationCode($code, $accessToken, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function issueIdTokenForRefresh(RefreshToken $refreshToken, string $accessToken, array $context = []): ?string
    {
        $provider = $this->options->idTokenProvider;

        if ($provider === null) {
            return null;
        }

        return $provider->issueForRefresh($refreshToken, $accessToken, $context);
    }
}
