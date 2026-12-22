<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Auth\Contracts\AuthException;
use Renesans\Http\Message\Response;

final class RequireAuthMiddleware implements MiddlewareInterface
{
    private readonly ?Closure $onUnauthenticated;

    public function __construct(
        callable|ResponseInterface|null $onUnauthenticated = null,
    ) {
        if ($onUnauthenticated instanceof ResponseInterface) {
            $response = $onUnauthenticated;
            $this->onUnauthenticated = static fn (ServerRequestInterface $request): ResponseInterface => $response;
        } elseif ($onUnauthenticated !== null) {
            $this->onUnauthenticated = Closure::fromCallable($onUnauthenticated);
        } else {
            $this->onUnauthenticated = null;
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $context = AuthMiddleware::contextFromRequest($request);

        if ($context === null || !$context->isAuthenticated()) {
            return $this->unauthenticated($request);
        }

        return $handler->handle($request);
    }

    public function unauthenticated(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->onUnauthenticated === null) {
            return new Response(401, ['Content-Type' => 'text/plain; charset=utf-8'], 'Unauthenticated');
        }

        $response = ($this->onUnauthenticated)($request);

        if (!$response instanceof ResponseInterface) {
            throw new AuthException('Unauthenticated handler must return a PSR-7 response.');
        }

        return $response;
    }
}
