<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Token;

use Renesans\OAuth2\Server\Model\RefreshToken;

final readonly class IssuedRefreshToken
{
    public function __construct(
        public string $value,
        public RefreshToken $token,
    ) {
    }
}
