<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Exception;

final class DeviceAuthorizationPendingException extends TokenRequestException
{
    public function __construct(?string $errorDescription = null, ?int $statusCode = null)
    {
        parent::__construct(
            'Device authorization is still pending' . ($errorDescription !== null ? ' (' . $errorDescription . ')' : ''),
            'authorization_pending',
            $errorDescription,
            $statusCode,
        );
    }
}
