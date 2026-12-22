<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Internal\CallableHandler;
use Renesans\Http\Internal\CallableMiddleware;
use Renesans\Http\Internal\ErrorHandlingHandler;
use Renesans\Http\Internal\MiddlewareHandler;
use Renesans\Http\Internal\RequestContext;
use Renesans\Http\Message\Response;
use Throwable;

/**
 * Builds the handler/middleware pipeline with a per-layer error boundary and
 * resolves errors raised by pipeline layers.
 *
 * @internal
 */
final class RequestPipeline
{
    /** @var RequestHandlerInterface|callable|null */
    private mixed $handler = null;

    /** @var list<MiddlewareInterface|callable> */
    private array $middlewares = [];

    private ?RequestHandlerInterface $dispatcher = null;

    public function __construct(
        private readonly ErrorResponseFactory $errors,
        private readonly RequestErrorTracker $errorTracker,
    ) {
    }

    public function setHandler(callable|RequestHandlerInterface $handler): void
    {
        $this->handler = $handler;
        $this->dispatcher = null;
    }

    public function use(MiddlewareInterface|callable $middleware): void
    {
        $this->middlewares[] = $middleware;
        $this->dispatcher = null;
    }

    public function dispatcher(): RequestHandlerInterface
    {
        if ($this->dispatcher !== null) {
            return $this->dispatcher;
        }

        $handler = $this->handler;

        if ($handler instanceof RequestHandlerInterface) {
            $pipeline = $handler;
        } elseif ($handler !== null) {
            $pipeline = new CallableHandler($handler);
        } else {
            $pipeline = new CallableHandler(
                static fn (): ResponseInterface => new Response(
                    404,
                    ['Content-Type' => 'text/plain'],
                    'Not Found',
                ),
            );
        }

        $this->dispatcher = $this->wrap($pipeline);

        return $this->dispatcher;
    }

    /**
     * Wraps a terminal handler with the configured middleware and per-layer
     * error boundaries. Used by regular HTTP dispatch and by upgrade
     * handshakes, so middleware post-processing also sees upgrade responses.
     */
    public function wrap(RequestHandlerInterface $handler): RequestHandlerInterface
    {
        $resolver = fn (Throwable $error, ServerRequestInterface $request): ResponseInterface => $this->resolveError(
            $error,
            $request,
        );
        $pipeline = new ErrorHandlingHandler($handler, $resolver);

        for ($index = \count($this->middlewares) - 1; $index >= 0; $index--) {
            $middleware = $this->middlewares[$index];
            $normalized = $middleware instanceof MiddlewareInterface
                ? $middleware
                : new CallableMiddleware($middleware);

            $pipeline = new ErrorHandlingHandler(
                new MiddlewareHandler($normalized, $pipeline),
                $resolver,
            );
        }

        return $pipeline;
    }

    public function resolveError(Throwable $error, ServerRequestInterface $request): ResponseInterface
    {
        $context = $request->getAttribute(RequestContext::class);

        if ($context instanceof RequestContext) {
            $this->errorTracker->record($context, $error);
            $request = $context->getRequest();
        }

        $request = $request->withoutAttribute(RequestContext::class);

        $response = $this->errors->resolve($error, $request);

        return $response->withHeader(InternalResponseHeaders::ERROR_RESPONSE, '1');
    }
}
