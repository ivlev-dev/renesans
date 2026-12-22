<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CallableMiddleware implements MiddlewareInterface
{
    /**
     * @param callable(ServerRequestInterface, RequestHandlerInterface): mixed $middleware
     */
    public function __construct(
        private readonly mixed $middleware,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $result = ($this->middleware)($request, $handler);

        if ($result instanceof ResponseInterface) {
            return $result;
        }

        return ResponseResolver::resolve($result);
    }
}
