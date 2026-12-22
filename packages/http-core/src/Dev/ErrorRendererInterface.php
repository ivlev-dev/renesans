<?php

declare(strict_types=1);

namespace Renesans\Http\Dev;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Renders an uncaught request error into an HTTP response.
 *
 * Implementations receive the current debug flag explicitly so the same
 * renderer instance can serve both development and production configurations.
 */
interface ErrorRendererInterface
{
    public function render(
        Throwable $error,
        ?ServerRequestInterface $request = null,
        bool $debug = false,
    ): ResponseInterface;
}
