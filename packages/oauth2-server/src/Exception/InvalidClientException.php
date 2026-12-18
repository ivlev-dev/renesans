<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Exception;

final class InvalidClientException extends OAuth2Exception
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $description = 'Client authentication failed', int $httpStatus = 401, array $headers = ['WWW-Authenticate' => 'Basic realm="oauth2"'])
    {
        parent::__construct('invalid_client', $description, $httpStatus, $headers);
    }
}
