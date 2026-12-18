<?php

declare(strict_types=1);

namespace Renesans\Cookie\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieJar;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;

final class CookieMiddlewareTest extends TestCase
{
    public function testJarIsAddedToRequestAndAppliedToResponse(): void
    {
        $middleware = new CookieMiddleware();
        $capturedJar = null;
        $handler = $this->handler(function (ServerRequestInterface $request) use (&$capturedJar): ResponseInterface {
            $capturedJar = CookieMiddleware::jarFromRequest($request);
            self::assertNotNull($capturedJar);
            self::assertSame($capturedJar, $request->getAttribute(CookieJar::class));
            $capturedJar->set(new Cookie('session', 'abc'));

            return new Response(200);
        });

        $response = $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler);

        self::assertInstanceOf(CookieJar::class, $capturedJar);
        self::assertSame(['session=abc; Path=/; HttpOnly; SameSite=Lax'], $response->getHeader('Set-Cookie'));
    }

    public function testExistingSetCookieAndJarRemoveArePreserved(): void
    {
        $middleware = new CookieMiddleware();
        $handler = $this->handler(function (ServerRequestInterface $request): ResponseInterface {
            $jar = CookieMiddleware::jarFromRequest($request);
            self::assertNotNull($jar);
            $jar->remove('old');

            return new Response(200, ['Set-Cookie' => 'direct=1; Path=/']);
        });

        $response = $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler);
        $headers = $response->getHeader('Set-Cookie');

        self::assertCount(2, $headers);
        self::assertSame('direct=1; Path=/', $headers[0]);
        self::assertStringStartsWith('old=;', $headers[1]);
    }

    public function testFreshJarPerRequest(): void
    {
        $middleware = new CookieMiddleware();
        $jars = [];
        $handler = $this->handler(function (ServerRequestInterface $request) use (&$jars): ResponseInterface {
            $jar = CookieMiddleware::jarFromRequest($request);
            self::assertNotNull($jar);
            $jars[] = $jar;
            $jar->set(new Cookie('r', (string) count($jars)));

            return new Response();
        });

        $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler);
        $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler);

        self::assertCount(2, $jars);
        self::assertNotSame($jars[0], $jars[1]);
        self::assertSame('1', $jars[0]->get('r')?->value);
        self::assertSame('2', $jars[1]->get('r')?->value);
        self::assertCount(1, $jars[0]->all());
        self::assertCount(1, $jars[1]->all());
    }

    public function testJarFromRequestReturnsNullWithoutAttribute(): void
    {
        self::assertNull(CookieMiddleware::jarFromRequest(new ServerRequest('GET', 'https://example.com/')));
    }

    public function testJarFromRequestReturnsNullForWrongAttributeType(): void
    {
        $request = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(CookieJar::class, 'nope');

        self::assertNull(CookieMiddleware::jarFromRequest($request));
    }

    private function handler(\Closure $callable): RequestHandlerInterface
    {
        return new class ($callable) implements RequestHandlerInterface
        {
            public function __construct(private readonly \Closure $callable)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $result = ($this->callable)($request);

                if (!$result instanceof ResponseInterface) {
                    throw new \RuntimeException('Handler must return a response');
                }

                return $result;
            }
        };
    }
}
