<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\RateLimit\RateLimitResult;

final class RateLimitExceededHandler
{
    public function __invoke(ServerRequestInterface $request, RateLimitResult $result): ResponseInterface
    {
        $body = json_encode(
            [
                'error' => 'rate_limited',
                'message' => 'Too Many Requests',
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        return new Response(429, ['Content-Type' => 'application/json; charset=utf-8'], $body);
    }
}
