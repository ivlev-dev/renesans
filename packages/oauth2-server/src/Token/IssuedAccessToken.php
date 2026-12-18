<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Token;

use Renesans\OAuth2\Server\Model\AccessToken;

final readonly class IssuedAccessToken
{
    public function __construct(
        public string $value,
        public AccessToken $token,
        public int $expiresIn,
        public string $tokenType = 'Bearer',
        public ?string $dpopJkt = null,
    ) {
    }
}
