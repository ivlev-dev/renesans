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

    private ?RequestHandlerInterface $terminal = null;

    public function __construct(
        private readonly ErrorResponseFactory $errors,
        private readonly RequestErrorTracker $errorTracker,
    ) {
    }

    public function setHandler(callable|RequestHandlerInterface $handler): void
    {
        $this->handler = $handler;
        $this->dispatcher = null;
        $this->terminal = null;
    }

    public function use(MiddlewareInterface|callable $middleware): void
    {
        $this->middlewares[] = $middleware;
        $this->dispatcher = null;
    }

    public function hasMiddlewares(): bool
    {
        return $this->middlewares !== [];
    }

    public function handleTerminal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->terminal()->handle($request);
    }

    public function handleError(Throwable $error, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->middlewares === []) {
            return $this->resolveError($error, $request);
        }

        $handler = new CallableHandler(static function () use ($error): ResponseInterface {
            throw $error;
        });

        return $this->wrap($handler)->handle($request);
    }

    public function dispatcher(): RequestHandlerInterface
    {
        if ($this->dispatcher !== null) {
            return $this->dispatcher;
        }

        $this->dispatcher = $this->wrap($this->terminal());

        return $this->dispatcher;
    }

    private function terminal(): RequestHandlerInterface
    {
        if ($this->terminal !== null) {
            return $this->terminal;
        }

        $handler = $this->handler;

        if ($handler instanceof RequestHandlerInterface) {
            $this->terminal = $handler;
        } elseif ($handler !== null) {
            $this->terminal = new CallableHandler($handler);
        } else {
            $this->terminal = new CallableHandler(
                static fn (): ResponseInterface => new Response(
                    404,
                    ['Content-Type' => 'text/plain'],
                    'Not Found',
                ),
            );
        }

        return $this->terminal;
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
