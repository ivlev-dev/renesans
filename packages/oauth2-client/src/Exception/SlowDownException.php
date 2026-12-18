<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Exception;

final class SlowDownException extends TokenRequestException
{
    public function __construct(?string $errorDescription = null, ?int $statusCode = null)
    {
        parent::__construct(
            'Device token polling is too frequent' . ($errorDescription !== null ? ' (' . $errorDescription . ')' : ''),
            'slow_down',
            $errorDescription,
            $statusCode,
        );
    }
}
