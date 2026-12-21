<?php

declare(strict_types=1);

namespace Renesans\Application\Tests\Fixtures;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;

final class TestHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/plain'], 'handler');
    }
}

final class InvokableHandler
{
    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/plain'], 'invokable');
    }
}

function test_handler_function(ServerRequestInterface $request): ResponseInterface
{
    return new Response(200, ['Content-Type' => 'text/plain'], 'function');
}

final class TestMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request);
    }
}

final class InvokableMiddleware
{
    public function __invoke(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request);
    }
}

final class TestErrorHandler
{
    public function __invoke(\Throwable $error, ?ServerRequestInterface $request = null): ResponseInterface
    {
        return new Response(500, ['Content-Type' => 'text/plain'], 'error');
    }
}

final class NotCallableValue
{
}

final class ScopedProbe implements \Renesans\DI\DisposableInterface
{
    private static int $nextId = 0;

    /** @var list<int> */
    public static array $disposed = [];

    public readonly int $id;

    public function __construct()
    {
        $this->id = ++self::$nextId;
    }

    public function dispose(): void
    {
        self::$disposed[] = $this->id;
    }

    public static function reset(): void
    {
        self::$nextId = 0;
        self::$disposed = [];
    }
}
