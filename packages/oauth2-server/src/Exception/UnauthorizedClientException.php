<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Exception;

final class UnauthorizedClientException extends OAuth2Exception
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $description = 'Client is not authorized to use this grant type', int $httpStatus = 400, array $headers = [])
    {
        parent::__construct('unauthorized_client', $description, $httpStatus, $headers);
    }
}
