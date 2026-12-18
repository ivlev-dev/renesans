<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Exception;

final class ExpiredTokenException extends TokenRequestException
{
    public function __construct(?string $errorDescription = null, ?int $statusCode = null)
    {
        parent::__construct(
            'Device code has expired' . ($errorDescription !== null ? ' (' . $errorDescription . ')' : ''),
            'expired_token',
            $errorDescription,
            $statusCode,
        );
    }
}
