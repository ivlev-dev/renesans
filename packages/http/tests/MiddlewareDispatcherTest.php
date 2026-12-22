<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\MiddlewareDispatcher;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use UnexpectedValueException;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;
use function Renesans\Coroutine\await;

require_once __DIR__ . '/HttpTestCase.php';

final class MiddlewareDispatcherTest extends HttpTestCase
{
    private function request(): ServerRequestInterface
    {
        return new ServerRequest('GET', 'http://localhost/test');
    }

    #[Test]
    public function middlewareRunsInOnionOrder(): void
    {
        $log = [];
        $handler = static function (ServerRequestInterface $request) use (&$log): ResponseInterface {
            $log[] = 'handler';

            return new Response(200, [], 'ok');
        };

        $middlewareA = static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (&$log): ResponseInterface {
            $log[] = 'A:before';
            $response = $next->handle($request);
            $log[] = 'A:after';

            return $response->withHeader('X-A', '1');
        };

        $middlewareB = static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (&$log): ResponseInterface {
            $log[] = 'B:before';
            $response = $next->handle($request);
            $log[] = 'B:after';

            return $response->withHeader('X-B', '1');
        };

        $dispatcher = (new MiddlewareDispatcher($handler))->withMiddleware($middlewareA, $middlewareB);
        $response = $dispatcher->handle($this->request());

        $this->assertSame(['A:before', 'B:before', 'handler', 'B:after', 'A:after'], $log);
        $this->assertSame('1', $response->getHeaderLine('X-A'));
        $this->assertSame('1', $response->getHeaderLine('X-B'));
    }

    #[Test]
    public function withMiddlewareReturnsNewImmutableInstance(): void
    {
        $base = new MiddlewareDispatcher(static fn (): ResponseInterface => new Response(200, [], 'base'));
        $with = $base->withMiddleware(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request)->withHeader('X-Mw', 'yes');
        });

        $baseResponse = $base->handle($this->request());
        $withResponse = $with->handle($this->request());

        $this->assertFalse($baseResponse->hasHeader('X-Mw'));
        $this->assertTrue($withResponse->hasHeader('X-Mw'));
    }

    #[Test]
    public function withAddedMiddlewareAppendsInnermost(): void
    {
        $log = [];
        $make = static function (string $name) use (&$log): callable {
            return static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (&$log, $name): ResponseInterface {
                $log[] = $name;

                return $next->handle($request);
            };
        };

        $dispatcher = (new MiddlewareDispatcher(static function () use (&$log): ResponseInterface {
            $log[] = 'handler';

            return new Response(200);
        }))
            ->withMiddleware($make('A'))
            ->withAddedMiddleware($make('B'));

        $dispatcher->handle($this->request());

        $this->assertSame(['A', 'B', 'handler'], $log);
    }

    #[Test]
    public function psr15MiddlewareCanShortCircuit(): void
    {
        $handlerCalled = false;
        $middleware = new class () implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return new Response(403, [], 'forbidden');
            }
        };
        $handler = static function () use (&$handlerCalled): ResponseInterface {
            $handlerCalled = true;

            return new Response(200);
        };

        $dispatcher = (new MiddlewareDispatcher($handler))->withMiddleware($middleware);
        $response = $dispatcher->handle($this->request());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($handlerCalled);
    }

    #[Test]
    public function psr15MiddlewareAndHandlerInterfacesAreSupported(): void
    {
        $middleware = new class () implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request)->withHeader('X-Psr', 'yes');
            }
        };
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], 'psr');
            }
        };

        $dispatcher = (new MiddlewareDispatcher($handler))->withMiddleware($middleware);
        $response = $dispatcher->handle($this->request());

        $this->assertSame('psr', (string) $response->getBody());
        $this->assertSame('yes', $response->getHeaderLine('X-Psr'));
    }

    #[Test]
    public function callableMiddlewareAndHandlerMayReturnFutures(): void
    {
        $request = $this->request();
        $response = $this->inCoroutine(function () use ($request): ResponseInterface {
            $middleware = static function (ServerRequestInterface $request, RequestHandlerInterface $next): mixed {
                return async(static function () use ($request, $next): ResponseInterface {
                    delay(0.005);

                    return $next->handle($request)->withHeader('X-Async-Mw', '1');
                });
            };
            $handler = static function (): mixed {
                return async(static function (): ResponseInterface {
                    delay(0.005);

                    return new Response(201, [], 'async-ok');
                });
            };

            $dispatcher = (new MiddlewareDispatcher($handler))->withMiddleware($middleware);

            return $dispatcher->handle($request);
        });

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('async-ok', (string) $response->getBody());
        $this->assertSame('1', $response->getHeaderLine('X-Async-Mw'));
    }

    #[Test]
    public function handlerReturningInvalidValueThrowsUnexpectedValueException(): void
    {
        $dispatcher = new MiddlewareDispatcher(static fn (): string => 'not-a-response');

        $this->expectException(UnexpectedValueException::class);
        $dispatcher->handle($this->request());
    }

    #[Test]
    public function futureResolvingToInvalidValueThrowsUnexpectedValueException(): void
    {
        $this->inCoroutine(function (): void {
            $dispatcher = new MiddlewareDispatcher(static function (): mixed {
                return async(static fn (): string => 'not-a-response');
            });

            try {
                $dispatcher->handle($this->request());
                $this->fail('Expected UnexpectedValueException');
            } catch (UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function callableMiddlewareReturningInvalidValueThrowsUnexpectedValueException(): void
    {
        $dispatcher = (new MiddlewareDispatcher(static fn (): ResponseInterface => new Response(200)))
            ->withMiddleware(static fn (): string => 'bad');

        $this->expectException(UnexpectedValueException::class);
        $dispatcher->handle($this->request());
    }
}
