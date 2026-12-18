<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Exception;

final class AccessDeniedException extends TokenRequestException
{
    public function __construct(?string $errorDescription = null, ?int $statusCode = null)
    {
        parent::__construct(
            'Device authorization was denied' . ($errorDescription !== null ? ' (' . $errorDescription . ')' : ''),
            'access_denied',
            $errorDescription,
            $statusCode,
        );
    }
}
