<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Exception;

final class AccessDeniedException extends OAuth2Exception
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $description = 'The resource owner denied the request', int $httpStatus = 403, array $headers = [])
    {
        parent::__construct('access_denied', $description, $httpStatus, $headers);
    }
}
