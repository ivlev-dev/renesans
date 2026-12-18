<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Token;

use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\RefreshToken;

interface IdTokenProviderInterface
{
    /**
     * @param array<string, mixed> $context
     */
    public function issueForAuthorizationCode(AuthorizationCode $code, string $accessToken, array $context = []): ?string;

    /**
     * @param array<string, mixed> $context
     */
    public function issueForRefresh(RefreshToken $refreshToken, string $accessToken, array $context = []): ?string;
}
