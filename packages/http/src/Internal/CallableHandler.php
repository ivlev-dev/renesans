<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CallableHandler implements RequestHandlerInterface
{
    /**
     * @param callable(ServerRequestInterface): mixed $handler
     */
    public function __construct(
        private readonly mixed $handler,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $result = ($this->handler)($request);

        if ($result instanceof ResponseInterface) {
            return $result;
        }

        return ResponseResolver::resolve($result);
    }
}
