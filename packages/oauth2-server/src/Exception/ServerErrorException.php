<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Exception;

final class ServerErrorException extends OAuth2Exception
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $description = 'The authorization server encountered an unexpected condition', int $httpStatus = 500, array $headers = [])
    {
        parent::__construct('server_error', $description, $httpStatus, $headers);
    }
}
