<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Cors\CorsMiddleware;
use Renesans\Http\Cors\CorsOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\MiddlewareDispatcher;

require_once __DIR__ . '/HttpTestCase.php';

final class CorsMiddlewareTest extends HttpTestCase
{
    private function dispatch(CorsMiddleware $cors, ServerRequestInterface $request): ResponseInterface
    {
        $handler = static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain', 'Vary' => 'Accept-Encoding'],
            'ok',
        );

        return (new MiddlewareDispatcher($handler))->withMiddleware($cors)->handle($request);
    }

    #[Test]
    public function simpleRequestGetsAllowOriginExposeHeadersAndVary(): void
    {
        $middleware = new CorsMiddleware(new CorsOptions(
            allowedOrigins: ['https://app.example.com'],
            exposedHeaders: ['X-Request-Id', 'X-Total-Count'],
            allowCredentials: true,
            maxAge: 600,
        ));

        $response = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/api', ['Origin' => 'https://app.example.com']),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', (string) $response->getBody());
        $this->assertSame('https://app.example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
        $this->assertSame('X-Request-Id, X-Total-Count', $response->getHeaderLine('Access-Control-Expose-Headers'));
        $this->assertSame('Accept-Encoding, Origin', $response->getHeaderLine('Vary'));
    }

    #[Test]
    public function wildcardOriginAndPatternMatchingAreSupported(): void
    {
        $wildcard = new CorsMiddleware(new CorsOptions(allowedOrigins: ['*']));
        $response = $this->dispatch(
            $wildcard,
            new ServerRequest('GET', 'http://localhost/api', ['Origin' => 'https://anything.example']),
        );
        $this->assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));

        $pattern = new CorsMiddleware(new CorsOptions(allowedOrigins: ['https://*.example.com']));
        $allowed = $this->dispatch(
            $pattern,
            new ServerRequest('GET', 'http://localhost/api', ['Origin' => 'https://tenant.example.com']),
        );
        $this->assertSame('https://tenant.example.com', $allowed->getHeaderLine('Access-Control-Allow-Origin'));

        $denied = $this->dispatch(
            $pattern,
            new ServerRequest('GET', 'http://localhost/api', ['Origin' => 'https://evil.test']),
        );
        $this->assertFalse($denied->hasHeader('Access-Control-Allow-Origin'));
        $this->assertSame('Accept-Encoding, Origin', $denied->getHeaderLine('Vary'));
    }

    #[Test]
    public function preflightHandlesAllowedOriginMethodHeadersCredentialsAndMaxAge(): void
    {
        $middleware = new CorsMiddleware(new CorsOptions(
            allowedOrigins: ['https://app.example.com'],
            allowedMethods: ['GET', 'POST'],
            allowedHeaders: ['Content-Type', 'X-Token'],
            allowCredentials: true,
            maxAge: 300,
        ));

        $request = new ServerRequest('OPTIONS', 'http://localhost/api', [
            'Origin' => 'https://app.example.com',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'Content-Type, X-Token',
        ]);

        $handlerCalled = false;
        $handler = static function () use (&$handlerCalled): ResponseInterface {
            $handlerCalled = true;

            return new Response(200);
        };

        $response = (new MiddlewareDispatcher($handler))->withMiddleware($middleware)->handle($request);

        $this->assertFalse($handlerCalled);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('https://app.example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertSame('GET, POST', $response->getHeaderLine('Access-Control-Allow-Methods'));
        $this->assertSame('Content-Type, X-Token', $response->getHeaderLine('Access-Control-Allow-Headers'));
        $this->assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
        $this->assertSame('300', $response->getHeaderLine('Access-Control-Max-Age'));
        $this->assertSame(
            'Origin, Access-Control-Request-Method, Access-Control-Request-Headers',
            $response->getHeaderLine('Vary'),
        );
    }

    #[Test]
    public function preflightWithDisallowedOriginOrMethodHasNoGrantHeaders(): void
    {
        $middleware = new CorsMiddleware(new CorsOptions(
            allowedOrigins: ['https://app.example.com'],
            allowedMethods: ['GET'],
            allowedHeaders: ['Content-Type'],
        ));

        $badOrigin = (new MiddlewareDispatcher(static fn (): ResponseInterface => new Response(200)))->withMiddleware($middleware)->handle(
            new ServerRequest('OPTIONS', 'http://localhost/api', [
                'Origin' => 'https://evil.test',
                'Access-Control-Request-Method' => 'GET',
            ]),
        );
        $this->assertSame(204, $badOrigin->getStatusCode());
        $this->assertFalse($badOrigin->hasHeader('Access-Control-Allow-Origin'));
        $this->assertFalse($badOrigin->hasHeader('Access-Control-Allow-Methods'));

        $badMethod = (new MiddlewareDispatcher(static fn (): ResponseInterface => new Response(200)))->withMiddleware($middleware)->handle(
            new ServerRequest('OPTIONS', 'http://localhost/api', [
                'Origin' => 'https://app.example.com',
                'Access-Control-Request-Method' => 'DELETE',
            ]),
        );
        $this->assertSame(204, $badMethod->getStatusCode());
        $this->assertFalse($badMethod->hasHeader('Access-Control-Allow-Origin'));

        $badHeader = (new MiddlewareDispatcher(static fn (): ResponseInterface => new Response(200)))->withMiddleware($middleware)->handle(
            new ServerRequest('OPTIONS', 'http://localhost/api', [
                'Origin' => 'https://app.example.com',
                'Access-Control-Request-Method' => 'GET',
                'Access-Control-Request-Headers' => 'X-Secret',
            ]),
        );
        $this->assertSame(204, $badHeader->getStatusCode());
        $this->assertFalse($badHeader->hasHeader('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function credentialsWithExplicitOriginsReflectOnlyAllowedOrigins(): void
    {
        $middleware = new CorsMiddleware(new CorsOptions(
            allowedOrigins: ['https://client.example'],
            allowCredentials: true,
        ));

        $allowed = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/api', ['Origin' => 'https://client.example']),
        );

        $this->assertSame('https://client.example', $allowed->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertSame('true', $allowed->getHeaderLine('Access-Control-Allow-Credentials'));

        $denied = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/api', ['Origin' => 'https://evil.example']),
        );

        $this->assertFalse($denied->hasHeader('Access-Control-Allow-Origin'));
        $this->assertFalse($denied->hasHeader('Access-Control-Allow-Credentials'));
    }

    #[Test]
    public function wildcardOriginsWithCredentialsAreRejectedAtConfigurationTime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('allowCredentials');

        new CorsOptions(
            allowedOrigins: ['*'],
            allowCredentials: true,
        );
    }

    #[Test]
    public function arrayConfigurationAlsoRejectsWildcardOriginsWithCredentials(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('allowCredentials');

        new CorsMiddleware([
            'allowed_origins' => ['*'],
            'allow_credentials' => true,
        ]);
    }

    #[Test]
    public function requestsWithoutOriginAreUntouched(): void
    {
        $middleware = new CorsMiddleware(new CorsOptions(allowedOrigins: ['https://app.example.com']));
        $response = $this->dispatch($middleware, new ServerRequest('GET', 'http://localhost/api'));

        $this->assertSame('ok', (string) $response->getBody());
        $this->assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
        $this->assertFalse($response->hasHeader('Vary') && \str_contains($response->getHeaderLine('Vary'), 'Origin'));
    }

    #[Test]
    public function optionsCanBeProvidedAsArrayAndInvalidValuesAreRejected(): void
    {
        $middleware = new CorsMiddleware([
            'allowed_origins' => ['https://example.com'],
            'allowed_methods' => ['get'],
            'allowed_headers' => ['x-test'],
            'allow_credentials' => true,
        ]);

        $preflight = (new MiddlewareDispatcher(static fn (): ResponseInterface => new Response(200)))->withMiddleware($middleware)->handle(
            new ServerRequest('OPTIONS', 'http://localhost', [
                'Origin' => 'https://example.com',
                'Access-Control-Request-Method' => 'GET',
                'Access-Control-Request-Headers' => 'X-Test',
            ]),
        );
        $this->assertSame('GET', $preflight->getHeaderLine('Access-Control-Allow-Methods'));

        foreach ([
            static fn () => new CorsOptions(allowedOrigins: []),
            static fn () => new CorsOptions(allowedMethods: []),
            static fn () => new CorsOptions(allowedOrigins: ['no-scheme']),
            static fn () => new CorsOptions(maxAge: -1),
            static fn () => new CorsOptions(allowedOrigins: ['*'], allowCredentials: true),
            static fn () => CorsOptions::fromArray(['unknown' => true]),
        ] as $case) {
            try {
                $case();
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function preflightCacheIsKeyedSafelyAndReturnsIndependentResponses(): void
    {
        $middleware = new CorsMiddleware(new CorsOptions(
            allowedOrigins: ['https://app.example.com'],
            allowedMethods: ['GET', 'POST'],
            allowedHeaders: ['Content-Type'],
            allowCredentials: true,
            maxAge: 600,
        ));
        $handler = static fn (): ResponseInterface => new Response(200);

        $request = new ServerRequest('OPTIONS', 'http://localhost/api', [
            'Origin' => 'https://app.example.com',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'Content-Type',
        ]);
        $first = $middleware->process($request, new class ($handler) implements RequestHandlerInterface {
            /** @param \Closure(): ResponseInterface $handler */
            public function __construct(private readonly \Closure $handler)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->handler)();
            }
        });
        $second = $middleware->process($request, new class ($handler) implements RequestHandlerInterface {
            /** @param \Closure(): ResponseInterface $handler */
            public function __construct(private readonly \Closure $handler)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->handler)();
            }
        });

        self::assertSame(204, $first->getStatusCode());
        self::assertSame('https://app.example.com', $first->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('true', $first->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('GET, POST', $first->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('Content-Type', $first->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertSame('600', $first->getHeaderLine('Access-Control-Max-Age'));
        self::assertSame(
            'Origin, Access-Control-Request-Method, Access-Control-Request-Headers',
            $first->getHeaderLine('Vary'),
        );
        self::assertNotSame($first, $second);

        $modified = $first->withHeader('Access-Control-Max-Age', '1');
        self::assertSame('1', $modified->getHeaderLine('Access-Control-Max-Age'));
        $third = $middleware->process($request, new class ($handler) implements RequestHandlerInterface {
            /** @param \Closure(): ResponseInterface $handler */
            public function __construct(private readonly \Closure $handler)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->handler)();
            }
        });
        self::assertSame('600', $third->getHeaderLine('Access-Control-Max-Age'));

        $invalidOrigin = $middleware->process(
            new ServerRequest('OPTIONS', 'http://localhost/api', [
                'Origin' => "https://app.example.com\0POST",
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'Content-Type',
            ]),
            new class ($handler) implements RequestHandlerInterface {
                /** @param \Closure(): ResponseInterface $handler */
                public function __construct(private readonly \Closure $handler)
                {
                }

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return ($this->handler)();
                }
            },
        );
        self::assertSame(204, $invalidOrigin->getStatusCode());
        self::assertFalse($invalidOrigin->hasHeader('Access-Control-Allow-Origin'));
        self::assertFalse($invalidOrigin->hasHeader('Access-Control-Allow-Credentials'));

        $allowedAgain = $middleware->process($request, new class ($handler) implements RequestHandlerInterface {
            /** @param \Closure(): ResponseInterface $handler */
            public function __construct(private readonly \Closure $handler)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->handler)();
            }
        });
        self::assertSame('https://app.example.com', $allowedAgain->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('600', $allowedAgain->getHeaderLine('Access-Control-Max-Age'));

        $differentHeaders = $middleware->process(
            new ServerRequest('OPTIONS', 'http://localhost/api', [
                'Origin' => 'https://app.example.com',
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'Authorization',
            ]),
            new class ($handler) implements RequestHandlerInterface {
                /** @param \Closure(): ResponseInterface $handler */
                public function __construct(private readonly \Closure $handler)
                {
                }

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return ($this->handler)();
                }
            },
        );
        self::assertFalse($differentHeaders->hasHeader('Access-Control-Allow-Origin'));
        self::assertFalse($differentHeaders->hasHeader('Access-Control-Allow-Credentials'));
    }

    #[Test]
    public function preflightCacheIsBounded(): void
    {
        $middleware = new CorsMiddleware(new CorsOptions(
            allowedOrigins: ['https://*.example.com'],
            allowedMethods: ['POST'],
            allowedHeaders: ['*'],
        ));
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };

        for ($i = 0; $i < 700; $i++) {
            $response = $middleware->process(
                new ServerRequest('OPTIONS', 'http://localhost/api', [
                    'Origin' => "https://tenant{$i}.example.com",
                    'Access-Control-Request-Method' => 'POST',
                    'Access-Control-Request-Headers' => 'X-Request-' . $i,
                ]),
                $handler,
            );
            self::assertSame(204, $response->getStatusCode());
            self::assertSame(
                "X-Request-{$i}",
                $response->getHeaderLine('Access-Control-Allow-Headers'),
            );
        }

        $stats = \Closure::bind(
            function (): array {
                return [\count($this->preflightCache), $this->preflightCacheBytes];
            },
            $middleware,
            CorsMiddleware::class,
        );
        self::assertIsCallable($stats);
        $result = $stats();
        self::assertIsArray($result);
        self::assertLessThanOrEqual(512, $result[0]);
        self::assertLessThanOrEqual(65536, $result[1]);
        self::assertGreaterThan(0, $result[0]);
    }
}
