<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Tracks the most specific request seen inside the pipeline so the error
 * boundary can hand middleware-added attributes (route, request_id, auth
 * context, tracing span) to the error handler.
 *
 * @internal
 */
final class RequestContext
{
    /** @var (\Closure(Throwable, ServerRequestInterface): ResponseInterface)|null */
    private ?\Closure $errorResolver;

    /**
     * @param (callable(Throwable, ServerRequestInterface): ResponseInterface)|null $errorResolver
     */
    public function __construct(
        private ServerRequestInterface $request,
        ?callable $errorResolver = null,
    ) {
        $this->errorResolver = $errorResolver === null ? null : \Closure::fromCallable($errorResolver);
    }

    public function update(ServerRequestInterface $request): void
    {
        if ($this->request !== $request) {
            $this->request = $request;
        }
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    public function canResolveErrors(): bool
    {
        return $this->errorResolver !== null;
    }

    public function resolveError(Throwable $error, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->errorResolver === null) {
            throw $error;
        }

        return ($this->errorResolver)($error, $request);
    }
}
