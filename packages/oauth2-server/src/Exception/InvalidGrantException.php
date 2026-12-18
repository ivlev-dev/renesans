<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Exception;

final class InvalidGrantException extends OAuth2Exception
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $description = 'Invalid grant', int $httpStatus = 400, array $headers = [])
    {
        parent::__construct('invalid_grant', $description, $httpStatus, $headers);
    }
}
