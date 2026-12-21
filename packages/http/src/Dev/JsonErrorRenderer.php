<?php

declare(strict_types=1);

namespace Renesans\Http\Dev;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Error\ExceptionMapper;
use Throwable;

/**
 * Renders errors as RFC 9457 Problem Details JSON.
 *
 * In production the mapper hides internal messages and never includes a trace;
 * when debug is enabled it adds the exception class and stack trace, matching
 * the framework's existing Problem Details behaviour.
 */
final class JsonErrorRenderer implements ErrorRendererInterface
{
    private readonly ExceptionMapper $mapper;

    public function __construct(?ExceptionMapper $mapper = null)
    {
        $this->mapper = $mapper ?? new ExceptionMapper();
    }

    public function render(
        Throwable $error,
        ?ServerRequestInterface $request = null,
        bool $debug = false,
    ): ResponseInterface {
        return $this->mapper->toResponse($error, $debug);
    }
}
