<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Exception;

final class ExpiredTokenException extends OAuth2Exception
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $description = 'The device code has expired', int $httpStatus = 400, array $headers = [])
    {
        parent::__construct('expired_token', $description, $httpStatus, $headers);
    }
}
