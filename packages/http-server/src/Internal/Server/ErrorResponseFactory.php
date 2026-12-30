<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Coroutine\Future;
use Renesans\Http\Dev\ErrorRendererInterface;
use Renesans\Http\Error\ExceptionMapper;
use Renesans\Http\Internal\HttpException;
use Renesans\Http\Message\ReasonPhrases;
use Renesans\Http\Message\Response;
use Throwable;

use function Renesans\Coroutine\await;

/**
 * Converts uncaught request errors into HTTP responses using the server's
 * error handler, renderer, Problem Details and debug configuration.
 *
 * @internal
 */
final class ErrorResponseFactory
{
    /** @var (callable(Throwable, ?ServerRequestInterface): mixed)|null */
    private mixed $errorHandler = null;

    private bool $problemDetails = false;

    private bool $errorDebug = false;

    private ?ErrorRendererInterface $errorRenderer = null;

    private readonly ExceptionMapper $exceptionMapper;

    public function __construct()
    {
        $this->exceptionMapper = new ExceptionMapper();
    }

    public function setProblemDetails(bool $enabled = true): void
    {
        $this->problemDetails = $enabled;
    }

    public function isProblemDetailsEnabled(): bool
    {
        return $this->problemDetails;
    }

    public function setErrorDebug(bool $enabled = true): void
    {
        $this->errorDebug = $enabled;
    }

    public function isErrorDebugEnabled(): bool
    {
        return $this->errorDebug;
    }

    public function setErrorRenderer(?ErrorRendererInterface $renderer): void
    {
        $this->errorRenderer = $renderer;
    }

    public function getErrorRenderer(): ?ErrorRendererInterface
    {
        return $this->errorRenderer;
    }

    public function setErrorHandler(?callable $handler): void
    {
        $this->errorHandler = $handler;
    }

    public function resolve(Throwable $error, ?ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->resolveInner($error, $request);

        if ($error instanceof HttpException && $error->shouldCloseConnection() && !$response->hasHeader('Connection')) {
            $response = $response->withHeader('Connection', 'close');
        }

        return $response;
    }

    private function resolveInner(Throwable $error, ?ServerRequestInterface $request): ResponseInterface
    {
        $handler = $this->errorHandler;

        if ($handler !== null) {
            try {
                $result = $handler($error, $request);

                while ($result instanceof Future) {
                    $result = await($result);
                }

                if ($result instanceof ResponseInterface) {
                    return $result;
                }
            } catch (Throwable) {
                // Custom error handler failure falls back to the default renderer.
            }
        }

        if ($this->errorRenderer !== null) {
            return $this->errorRenderer->render($error, $request, $this->errorDebug);
        }

        if ($this->shouldUseProblemDetails($error, $request)) {
            return $this->exceptionMapper->toResponse($error, $this->errorDebug);
        }

        return new Response(500, ['Content-Type' => 'text/plain'], 'Internal Server Error');
    }

    private function shouldUseProblemDetails(Throwable $error, ?ServerRequestInterface $request): bool
    {
        if ($this->problemDetails) {
            return true;
        }

        if (
            $error instanceof \Renesans\Http\Exception\HttpException
            || $error instanceof HttpException
        ) {
            return true;
        }

        if ($this->exceptionMapper->statusFor($error) !== 500) {
            return true;
        }

        if ($request !== null) {
            $accept = \strtolower($request->getHeaderLine('Accept'));

            if (
                \str_contains($accept, 'application/problem+json')
                || \str_contains($accept, 'application/json')
                || \str_contains($accept, '+json')
            ) {
                return true;
            }
        }

        return false;
    }
}
