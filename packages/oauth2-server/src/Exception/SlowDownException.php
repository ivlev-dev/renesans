<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Exception;

final class SlowDownException extends OAuth2Exception
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $description = 'Polling is too frequent', int $httpStatus = 400, array $headers = [])
    {
        parent::__construct('slow_down', $description, $httpStatus, $headers);
    }
}
