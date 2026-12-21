<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;

final class CsrfFailureHandler
{
    public function __invoke(
        ServerRequestInterface $request,
        ?string $providedToken,
        string $reason,
    ): ResponseInterface {
        $body = json_encode(
            [
                'error' => 'csrf_failed',
                'message' => 'Invalid CSRF token',
                'reason' => $reason,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        return new Response(403, ['Content-Type' => 'application/json; charset=utf-8'], $body);
    }
}
