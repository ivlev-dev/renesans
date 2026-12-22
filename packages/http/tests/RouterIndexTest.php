<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;

final class RouterIndexTest extends TestCase
{
    private static function text(string $body): \Closure
    {
        return static fn (ServerRequestInterface $request): ResponseInterface => new Response(200, [], $body);
    }

    private static function request(string $method, string $path): ServerRequest
    {
        return new ServerRequest($method, 'http://localhost' . $path);
    }

    #[Test]
    public function staticAndSafeDynamicRoutesRespectRegistrationOrder(): void
    {
        $router = new Router();
        $router->get('/items/special', self::text('static'));
        $router->get('/items/{id:\d+}', self::text('dynamic'));

        self::assertSame('static', (string) $router->handle(self::request('GET', '/items/special'))->getBody());
        self::assertSame('dynamic', (string) $router->handle(self::request('GET', '/items/42'))->getBody());
        self::assertSame(404, $router->handle(self::request('GET', '/items/abc'))->getStatusCode());

        $dynamicFirst = new Router();
        $dynamicFirst->get('/items/{id}', self::text('dynamic'));
        $dynamicFirst->get('/items/special', self::text('static'));

        self::assertSame('dynamic', (string) $dynamicFirst->handle(self::request('GET', '/items/special'))->getBody());
        self::assertSame('dynamic', (string) $dynamicFirst->handle(self::request('GET', '/items/other'))->getBody());
    }

    #[Test]
    public function complexRoutePatternsStayOrderedWithIndexedRoutes(): void
    {
        $safeFirst = new Router();
        $safeFirst->get('/files/{name}', self::text('safe'));
        $safeFirst->get('/files/{path:.+}', self::text('complex'));

        self::assertSame('safe', (string) $safeFirst->handle(self::request('GET', '/files/a.txt'))->getBody());
        self::assertSame('complex', (string) $safeFirst->handle(self::request('GET', '/files/a/b.txt'))->getBody());

        $complexFirst = new Router();
        $complexFirst->get('/files/{path:.+}', self::text('complex'));
        $complexFirst->get('/files/{name}', self::text('safe'));

        self::assertSame('complex', (string) $complexFirst->handle(self::request('GET', '/files/a.txt'))->getBody());
    }

    #[Test]
    public function mixedSegmentPatternsFallBackToRegexAndExtractParameters(): void
    {
        $router = new Router();
        $router->get('/download/{name}.{ext}', static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, [], $request->getAttribute('name') . '|' . $request->getAttribute('ext'));
        });

        $response = $router->handle(self::request('GET', '/download/archive.tar.gz'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('archive.tar|gz', (string) $response->getBody());
    }

    #[Test]
    public function safePatternsWithOptionalEmptySegmentsWork(): void
    {
        $router = new Router();
        $router->get('/x/{p:\d*}/y', static fn (ServerRequestInterface $r): ResponseInterface => new Response(200, [], 'd:' . $r->getAttribute('p')));
        $router->get('/z/{p:[^/]*}/end', static fn (ServerRequestInterface $r): ResponseInterface => new Response(200, [], 'a:' . $r->getAttribute('p')));

        self::assertSame('d:', (string) $router->handle(self::request('GET', '/x//y'))->getBody());
        self::assertSame('d:123', (string) $router->handle(self::request('GET', '/x/123/y'))->getBody());
        self::assertSame(404, $router->handle(self::request('GET', '/x/abc/y'))->getStatusCode());
        self::assertSame('a:', (string) $router->handle(self::request('GET', '/z//end'))->getBody());
        self::assertSame('a:abc', (string) $router->handle(self::request('GET', '/z/abc/end'))->getBody());
    }

    #[Test]
    public function trailingSlashIsPartOfTheRouteStructure(): void
    {
        $router = new Router();
        $router->get('/u/{id:\d+}', self::text('plain'));
        $router->get('/u/{id:\d+}/', self::text('slash'));

        self::assertSame('plain', (string) $router->handle(self::request('GET', '/u/5'))->getBody());
        self::assertSame('slash', (string) $router->handle(self::request('GET', '/u/5/'))->getBody());
    }

    #[Test]
    public function methodsHeadFallback405AndAnyRoutesUseTheIndex(): void
    {
        $router = new Router();
        $router->get('/users/{id:\d+}', self::text('get'));
        $router->delete('/users/{id:\d+}', self::text('delete'));
        $router->options('/users/{id}', self::text('options'));
        $router->post('/users/{id:\d+}', self::text('post'));
        $router->any('/anything/{x}', self::text('any'));

        self::assertSame('get', (string) $router->handle(self::request('GET', '/users/7'))->getBody());
        self::assertSame('get', (string) $router->handle(self::request('HEAD', '/users/7'))->getBody());
        self::assertSame('post', (string) $router->handle(self::request('POST', '/users/7'))->getBody());
        self::assertSame('delete', (string) $router->handle(self::request('DELETE', '/users/7'))->getBody());
        self::assertSame('options', (string) $router->handle(self::request('OPTIONS', '/users/7'))->getBody());
        self::assertSame('any', (string) $router->handle(self::request('PATCH', '/anything/value'))->getBody());
        self::assertSame(404, $router->handle(self::request('GET', '/users/7/extra'))->getStatusCode());

        $allowed = $router->handle(self::request('PUT', '/users/7'));
        self::assertSame(405, $allowed->getStatusCode());
        self::assertSame('GET, HEAD, DELETE, OPTIONS, POST', $allowed->getHeaderLine('Allow'));
    }

    #[Test]
    public function largerDynamicTablesUseTrieIndexAndKeepComplexOrder(): void
    {
        $complexFirst = new Router();
        $complexFirst->get('/items/{path:.+}', self::text('complex'));

        for ($i = 1; $i <= 7; $i++) {
            $complexFirst->get(
                '/items/{id:\d+}/' . $i,
                static fn (ServerRequestInterface $r): ResponseInterface => new Response(200, [], 'item' . $r->getAttribute('id')),
            );
        }

        $complexFirst->get('/items/fixed', self::text('static'));

        self::assertSame('complex', (string) $complexFirst->handle(self::request('GET', '/items/5/3'))->getBody());
        self::assertSame('complex', (string) $complexFirst->handle(self::request('GET', '/items/fixed'))->getBody());

        $indexed = new Router();
        $indexed->get('/items/fixed', self::text('static'));

        for ($i = 1; $i <= 7; $i++) {
            $indexed->get(
                '/items/{id:\d+}/' . $i,
                static fn (ServerRequestInterface $r): ResponseInterface => new Response(200, [], 'item' . $r->getAttribute('id')),
            );
        }

        $indexed->get('/items/{path:.+}', self::text('complex'));

        self::assertSame('static', (string) $indexed->handle(self::request('GET', '/items/fixed'))->getBody());
        self::assertSame('item5', (string) $indexed->handle(self::request('GET', '/items/5/3'))->getBody());
        self::assertSame('complex', (string) $indexed->handle(self::request('GET', '/items/abc/3'))->getBody());
        self::assertSame('complex', (string) $indexed->handle(self::request('GET', '/items/5/99'))->getBody());
        self::assertSame(404, $indexed->handle(self::request('GET', '/missing/5/99'))->getStatusCode());
    }

    #[Test]
    public function duplicateStructuralRoutesUseFirstRegistration(): void
    {
        $router = new Router();
        $router->get('/u/{id}', static fn (ServerRequestInterface $r): ResponseInterface => new Response(200, [], 'first:' . $r->getAttribute('id')));
        $router->get('/u/{name}', static fn (ServerRequestInterface $r): ResponseInterface => new Response(200, [], 'second:' . $r->getAttribute('name')));

        self::assertSame('first:42', (string) $router->handle(self::request('GET', '/u/42'))->getBody());
    }

    #[Test]
    public function groupPrefixesAndRoutesAddedAfterFirstDispatchAreIndexed(): void
    {
        $router = new Router();
        $router->group('/api', function (Router $router): void {
            $router->get('/v1/users/{id:\d+}', static fn (ServerRequestInterface $r): ResponseInterface => new Response(200, [], 'v1:' . $r->getAttribute('id')));
        });

        self::assertSame('v1:9', (string) $router->handle(self::request('GET', '/api/v1/users/9'))->getBody());

        $router->post('/api/v1/users/{id:\d+}', self::text('created'));
        self::assertSame('created', (string) $router->handle(self::request('POST', '/api/v1/users/9'))->getBody());
        self::assertSame('v1:9', (string) $router->handle(self::request('HEAD', '/api/v1/users/9'))->getBody());
    }
}
