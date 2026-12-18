<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Dpop;

use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Throwable;

final class DpopException extends OAuth2Exception
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $description = 'Invalid DPoP proof',
        string $error = 'invalid_dpop_proof',
        int $httpStatus = 400,
        array $headers = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($error, $description, $httpStatus, $headers, $previous);
    }
}
