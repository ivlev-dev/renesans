<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Token\IdTokenProviderInterface;

final class OidcIdTokenProvider implements IdTokenProviderInterface
{
    public function __construct(
        private readonly IdTokenIssuer $issuer,
    ) {
    }

    public function issueForAuthorizationCode(AuthorizationCode $code, string $accessToken, array $context = []): ?string
    {
        if (!$code->scopes->contains('openid')) {
            return null;
        }

        $extraClaims = [];
        $dpopJkt = $context['dpopJkt'] ?? null;
        if (is_string($dpopJkt) && $dpopJkt !== '') {
            $extraClaims['cnf'] = ['jkt' => $dpopJkt];
        }

        $rawCode = $context['code'] ?? null;

        return $this->issuer->issue(
            subject: $code->userId,
            clientId: $code->clientId,
            scopes: $code->scopes->toArray(),
            nonce: $code->nonce,
            accessToken: $accessToken,
            authTime: $code->authTime,
            extraClaims: $extraClaims,
            code: is_string($rawCode) ? $rawCode : null,
        );
    }

    public function issueForRefresh(RefreshToken $refreshToken, string $accessToken, array $context = []): ?string
    {
        if (!$refreshToken->scopes->contains('openid') || $refreshToken->userId === null) {
            return null;
        }

        $extraClaims = [];
        $dpopJkt = $context['dpopJkt'] ?? null;
        if (is_string($dpopJkt) && $dpopJkt !== '') {
            $extraClaims['cnf'] = ['jkt' => $dpopJkt];
        }

        return $this->issuer->issue(
            subject: $refreshToken->userId,
            clientId: $refreshToken->clientId,
            scopes: $refreshToken->scopes->toArray(),
            accessToken: $accessToken,
            authTime: $refreshToken->authTime ?? $refreshToken->createdAt,
            extraClaims: $extraClaims,
        );
    }
}
