<?php

declare(strict_types=1);

namespace Renesans\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Internal\CallableHandler;
use Renesans\Http\Internal\CallableMiddleware;
use Renesans\Http\Internal\MiddlewareHandler;

final class MiddlewareDispatcher implements RequestHandlerInterface
{
    /** @var list<MiddlewareInterface> */
    private array $middlewares = [];

    private readonly RequestHandlerInterface $handler;

    private ?RequestHandlerInterface $pipeline = null;

    /**
     * @param callable(ServerRequestInterface): mixed|RequestHandlerInterface $handler
     */
    public function __construct(callable|RequestHandlerInterface $handler)
    {
        $this->handler = $handler instanceof RequestHandlerInterface
            ? $handler
            : new CallableHandler($handler);
    }

    /**
     * Prepends middleware so that the passed middleware are outermost and the first one runs first.
     */
    public function withMiddleware(MiddlewareInterface|callable ...$middleware): self
    {
        $new = clone $this;
        $new->middlewares = \array_merge($this->normalizeMiddleware($middleware), $this->middlewares);
        $new->pipeline = null;

        return $new;
    }

    /**
     * Appends middleware to the end of the chain, making it innermost next to the handler.
     */
    public function withAddedMiddleware(MiddlewareInterface|callable $middleware): self
    {
        $new = clone $this;
        $new->middlewares = \array_merge($this->middlewares, $this->normalizeMiddleware([$middleware]));
        $new->pipeline = null;

        return $new;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $pipeline = $this->pipeline;

        if ($pipeline === null) {
            $pipeline = $this->buildPipeline();
        }

        return $pipeline->handle($request);
    }

    /**
     * @param array<array-key, MiddlewareInterface|callable> $middleware
     * @return list<MiddlewareInterface>
     */
    private function normalizeMiddleware(array $middleware): array
    {
        $normalized = [];

        foreach ($middleware as $item) {
            $normalized[] = $item instanceof MiddlewareInterface
                ? $item
                : new CallableMiddleware($item);
        }

        return $normalized;
    }

    private function buildPipeline(): RequestHandlerInterface
    {
        if ($this->pipeline !== null) {
            return $this->pipeline;
        }

        $pipeline = $this->handler;

        for ($index = \count($this->middlewares) - 1; $index >= 0; $index--) {
            $pipeline = new MiddlewareHandler($this->middlewares[$index], $pipeline);
        }

        $this->pipeline = $pipeline;

        return $pipeline;
    }
}
