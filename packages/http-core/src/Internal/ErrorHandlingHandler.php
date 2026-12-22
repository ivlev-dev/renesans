<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Error boundary around one pipeline layer. Exceptions are converted into a
 * regular Response at the failing layer, so outer middleware still run their
 * post-processing (security headers, cookies, request id, tracing, etc.).
 *
 * @internal
 */
final class ErrorHandlingHandler implements RequestHandlerInterface
{
    /**
     * @param \Closure(Throwable, ServerRequestInterface): ResponseInterface $resolve
     */
    public function __construct(
        private readonly RequestHandlerInterface $next,
        private readonly \Closure $resolve,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $context = $request->getAttribute(RequestContext::class);

        if ($context instanceof RequestContext) {
            $context->update($request);
        }

        try {
            return $this->next->handle($request);
        } catch (Throwable $error) {
            $resolvedRequest = $context instanceof RequestContext
                ? $context->getRequest()
                : $request;

            return ($this->resolve)($error, $resolvedRequest);
        }
    }
}
