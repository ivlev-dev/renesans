<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Exception;

final class UnsupportedGrantTypeException extends OAuth2Exception
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $description = 'Unsupported grant type', int $httpStatus = 400, array $headers = [])
    {
        parent::__construct('unsupported_grant_type', $description, $httpStatus, $headers);
    }
}
