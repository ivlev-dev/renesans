<?php

declare(strict_types=1);

use App\Http\Middleware\RequestIdMiddleware;
use Renesans\Auth\AuthMiddleware;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Http\Router;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Session\SessionMiddleware;

return [
    'address' => $env?->get('HTTP_ADDRESS', '127.0.0.1:8080') ?? '127.0.0.1:8080',
    'handler' => Router::class,
    'middleware' => [
        RequestIdMiddleware::class,
        SecurityHeadersMiddleware::class,
        SessionMiddleware::class,
        RateLimitMiddleware::class,
        AuthMiddleware::class,
        CsrfMiddleware::class,
    ],
    'options' => [
        'max_body_bytes' => 1048576,
        'keep_alive_timeout' => 15.0,
    ],
];
