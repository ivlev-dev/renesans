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

final class RequireAbilityMiddleware implements MiddlewareInterface
{
    private readonly ?Closure $onUnauthenticated;

    private readonly ?Closure $onForbidden;

    /**
     * @param array<array-key, mixed> $arguments
     */
    public function __construct(
        private readonly string $ability,
        callable|ResponseInterface|null $onUnauthenticated = null,
        callable|ResponseInterface|null $onForbidden = null,
        private readonly array $arguments = [],
    ) {
        if ($ability === '') {
            throw new \InvalidArgumentException('Ability name must not be empty.');
        }

        $this->onUnauthenticated = self::normalizeHandler($onUnauthenticated);
        $this->onForbidden = self::normalizeHandler($onForbidden);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $context = AuthMiddleware::contextFromRequest($request);

        if ($context === null || !$context->isAuthenticated()) {
            return $this->respond($this->onUnauthenticated, $request, 401, 'Unauthenticated');
        }

        if (!$context->can($this->ability, ...$this->arguments)) {
            return $this->respond($this->onForbidden, $request, 403, 'Forbidden');
        }

        return $handler->handle($request);
    }

    private static function normalizeHandler(callable|ResponseInterface|null $handler): ?Closure
    {
        if ($handler instanceof ResponseInterface) {
            return static fn (ServerRequestInterface $request): ResponseInterface => $handler;
        }

        return $handler === null ? null : Closure::fromCallable($handler);
    }

    private function respond(?Closure $handler, ServerRequestInterface $request, int $status, string $message): ResponseInterface
    {
        if ($handler === null) {
            return new Response($status, ['Content-Type' => 'text/plain; charset=utf-8'], $message);
        }

        $response = $handler($request);

        if (!$response instanceof ResponseInterface) {
            throw new AuthException('Authorization error handler must return a PSR-7 response.');
        }

        return $response;
    }
}
