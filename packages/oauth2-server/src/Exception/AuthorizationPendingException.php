<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Exception;

final class AuthorizationPendingException extends OAuth2Exception
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $description = 'The authorization request is still pending', int $httpStatus = 400, array $headers = [])
    {
        parent::__construct('authorization_pending', $description, $httpStatus, $headers);
    }
}
