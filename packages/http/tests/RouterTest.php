<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Internal\RequestContext;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;
use Throwable;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';

final class RouterTest extends HttpTestCase
{
    private function request(string $method, string $uri): ServerRequestInterface
    {
        return new ServerRequest($method, $uri);
    }

    private function text(string $text, int $status = 200): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'text/plain'], $text);
    }

    #[Test]
    public function staticRoutesMatchByMethod(): void
    {
        $router = new Router();
        $router
            ->get('/get', fn (): ResponseInterface => $this->text('get'))
            ->post('/post', fn (): ResponseInterface => $this->text('post'))
            ->put('/put', fn (): ResponseInterface => $this->text('put'))
            ->patch('/patch', fn (): ResponseInterface => $this->text('patch'))
            ->delete('/delete', fn (): ResponseInterface => $this->text('delete'))
            ->options('/options', fn (): ResponseInterface => $this->text('options'))
            ->head('/head', fn (): ResponseInterface => $this->text('head'));

        $cases = [
            ['GET', '/get', 'get'],
            ['POST', '/post', 'post'],
            ['PUT', '/put', 'put'],
            ['PATCH', '/patch', 'patch'],
            ['DELETE', '/delete', 'delete'],
            ['OPTIONS', '/options', 'options'],
        ];

        foreach ($cases as [$method, $path, $body]) {
            $response = $router->handle($this->request($method, 'http://localhost' . $path));
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($body, (string) $response->getBody());
        }

        $head = $router->handle($this->request('HEAD', 'http://localhost/head'));
        $this->assertSame(200, $head->getStatusCode());
        $this->assertSame('head', (string) $head->getBody());
    }

    #[Test]
    public function parametersAreExtractedDecodedAndExposedAsAttributes(): void
    {
        $captured = null;
        $router = new Router();
        $router->get('/users/{id}/posts/{slug}', function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = $request;

            return $this->text('matched');
        });

        $response = $router->handle($this->request('GET', 'http://localhost/users/42/posts/hello%20world'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertInstanceOf(ServerRequestInterface::class, $captured);
        $this->assertSame('42', $captured->getAttribute('id'));
        $this->assertSame('hello world', $captured->getAttribute('slug'));
        $this->assertSame(
            ['id' => '42', 'slug' => 'hello world'],
            $captured->getAttribute('_route_params'),
        );
        $this->assertSame('/users/{id}/posts/{slug}', $captured->getAttribute('_route'));
    }

    #[Test]
    public function routeParametersDoNotOverwriteTrustedRequestAttributes(): void
    {
        $captured = null;
        $router = new Router();
        $router->get('/users/{user}', function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = $request;

            return $this->text('ok');
        });

        $request = (new ServerRequest('GET', 'http://localhost/users/attacker'))->withAttribute('user', 'trusted-user');
        $response = $router->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame('trusted-user', $captured->getAttribute('user'));
        $this->assertSame(['user' => 'attacker'], $captured->getAttribute('_route_params'));
    }

    #[Test]
    public function reservedRouteParameterNamesAreRejected(): void
    {
        $router = new Router();

        foreach (['/{_route}', '/{_route_params}', '/{_id}'] as $path) {
            try {
                $router->get($path, fn (): ResponseInterface => $this->text('x'));
                $this->fail('Expected InvalidArgumentException for ' . $path);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function routeMiddlewarePostProcessesResolvedControllerErrors(): void
    {
        $router = new Router();
        $router->get('/fail/{id}', static function (): ResponseInterface {
            throw new \RuntimeException('boom');
        }, static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request)->withHeader('X-Route-After', 'yes');
        });

        $context = new RequestContext(
            new ServerRequest('GET', 'http://localhost/fail/7'),
            static fn (Throwable $error): ResponseInterface => new Response(500, ['X-Resolved' => 'yes'], $error->getMessage()),
        );
        $request = (new ServerRequest('GET', 'http://localhost/fail/7'))
            ->withAttribute(RequestContext::class, $context);
        $response = $router->handle($request);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('yes', $response->getHeaderLine('X-Route-After'));
        $this->assertSame('yes', $response->getHeaderLine('X-Resolved'));
        $this->assertSame('boom', (string) $response->getBody());
        $this->assertSame('/fail/{id}', $context->getRequest()->getAttribute('_route'));
        $this->assertSame(['id' => '7'], $context->getRequest()->getAttribute('_route_params'));
    }

    #[Test]
    public function regexParametersAreSupportedIncludingNestedQuantifiers(): void
    {
        $router = new Router();
        $router->get('/items/{id:\d+}', fn (ServerRequestInterface $request): ResponseInterface => $this->text((string) $request->getAttribute('id')));
        $router->get('/code/{code:[A-Z]{2}\d{2}}', fn (ServerRequestInterface $request): ResponseInterface => $this->text((string) $request->getAttribute('code')));

        $this->assertSame('123', (string) $router->handle($this->request('GET', 'http://localhost/items/123'))->getBody());
        $this->assertSame(404, $router->handle($this->request('GET', 'http://localhost/items/abc'))->getStatusCode());
        $this->assertSame('AB12', (string) $router->handle($this->request('GET', 'http://localhost/code/AB12'))->getBody());
    }

    #[Test]
    public function firstMatchingRouteWins(): void
    {
        $router = new Router();
        $router
            ->get('/items/{id}', fn (ServerRequestInterface $request): ResponseInterface => $this->text('generic:' . $request->getAttribute('id')))
            ->get('/items/special', fn (): ResponseInterface => $this->text('special'));

        $response = $router->handle($this->request('GET', 'http://localhost/items/special'));
        $this->assertSame('generic:special', (string) $response->getBody());

        $router2 = new Router();
        $router2
            ->get('/items/special', fn (): ResponseInterface => $this->text('special'))
            ->get('/items/{id}', fn (ServerRequestInterface $request): ResponseInterface => $this->text('generic:' . $request->getAttribute('id')));

        $response2 = $router2->handle($this->request('GET', 'http://localhost/items/special'));
        $this->assertSame('special', (string) $response2->getBody());
    }

    #[Test]
    public function unknownPathUsesNotFoundHandler(): void
    {
        $router = new Router();
        $router->get('/known', fn (): ResponseInterface => $this->text('known'));
        $response = $router->handle($this->request('GET', 'http://localhost/unknown'));
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Not Found', (string) $response->getBody());
        $this->assertSame('text/plain', $response->getHeaderLine('Content-Type'));

        $customInterface = new Router(new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(404, ['X-Custom' => '1'], 'custom-404');
            }
        });
        $custom = $customInterface->handle($this->request('GET', 'http://localhost/none'));
        $this->assertSame('custom-404', (string) $custom->getBody());
        $this->assertSame('1', $custom->getHeaderLine('X-Custom'));

        $customCallable = new Router(fn (): ResponseInterface => new Response(404, [], 'callable-404'));
        $this->assertSame('callable-404', (string) $customCallable->handle($this->request('GET', 'http://localhost/none'))->getBody());
    }

    #[Test]
    public function wrongMethodReturns405WithAllowHeader(): void
    {
        $router = new Router();
        $router
            ->get('/resource', fn (): ResponseInterface => $this->text('get'))
            ->post('/resource', fn (): ResponseInterface => $this->text('post'))
            ->put('/resource', fn (): ResponseInterface => $this->text('put'));

        $response = $router->handle($this->request('DELETE', 'http://localhost/resource'));
        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET, HEAD, POST, PUT', $response->getHeaderLine('Allow'));
        $this->assertSame('Method Not Allowed', (string) $response->getBody());
    }

    #[Test]
    public function headFallsBackToGetRouteUnlessExplicitHeadExists(): void
    {
        $router = new Router();
        $router->get('/page', fn (): ResponseInterface => $this->text('get-page'));

        $fallback = $router->handle($this->request('HEAD', 'http://localhost/page'));
        $this->assertSame(200, $fallback->getStatusCode());
        $this->assertSame('get-page', (string) $fallback->getBody());

        $router->head('/page', fn (): ResponseInterface => $this->text('explicit-head'));
        $explicit = $router->handle($this->request('HEAD', 'http://localhost/page'));
        $this->assertSame('explicit-head', (string) $explicit->getBody());
    }

    #[Test]
    public function anyRouteMatchesEveryMethod(): void
    {
        $router = new Router();
        $router->any('/any', fn (ServerRequestInterface $request): ResponseInterface => $this->text($request->getMethod()));
        $router->addRoute('any', '/any2', fn (ServerRequestInterface $request): ResponseInterface => $this->text($request->getMethod()));

        $this->assertSame('GET', (string) $router->handle($this->request('GET', 'http://localhost/any'))->getBody());
        $this->assertSame('DELETE', (string) $router->handle($this->request('DELETE', 'http://localhost/any'))->getBody());
        $this->assertSame('PATCH', (string) $router->handle($this->request('PATCH', 'http://localhost/any2'))->getBody());
    }

    #[Test]
    public function psr15HandlerAndFutureCallableAreSupported(): void
    {
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], 'psr15');
            }
        };
        $router = new Router();
        $router->get('/psr', $handler);

        $this->assertSame('psr15', (string) $router->handle($this->request('GET', 'http://localhost/psr'))->getBody());

        $router->get('/future', static fn (): mixed => async(static function (): ResponseInterface {
            delay(0.005);

            return new Response(200, [], 'future');
        }));

        $this->inCoroutine(function () use ($router): void {
            $response = $router->handle($this->request('GET', 'http://localhost/future'));
            $this->assertSame('future', (string) $response->getBody());
        });
    }

    #[Test]
    public function trailingSlashIsStrictAndRootRouteWorks(): void
    {
        $router = new Router();
        $router->get('/', fn (): ResponseInterface => $this->text('root'));
        $router->get('/strict', fn (): ResponseInterface => $this->text('strict'));

        $this->assertSame('root', (string) $router->handle($this->request('GET', 'http://localhost/'))->getBody());
        $this->assertSame('strict', (string) $router->handle($this->request('GET', 'http://localhost/strict'))->getBody());
        $this->assertSame(404, $router->handle($this->request('GET', 'http://localhost/strict/'))->getStatusCode());
    }

    #[Test]
    public function mixedStaticDynamicAndWildcardRoutesPreserveOrderAndMethodFallback(): void
    {
        $router = new Router();
        $router
            ->get('/items/{id}', fn (ServerRequestInterface $request): ResponseInterface => $this->text('dynamic:' . $request->getAttribute('id')))
            ->get('/items/special', fn (): ResponseInterface => $this->text('static'))
            ->post('/items/special', fn (): ResponseInterface => $this->text('post'))
            ->any('/any/{name}', fn (ServerRequestInterface $request): ResponseInterface => $this->text('any:' . $request->getAttribute('name')))
            ->get('/page', fn (): ResponseInterface => $this->text('page'));

        $this->assertSame('dynamic:42', (string) $router->handle($this->request('GET', 'http://localhost/items/42'))->getBody());
        $this->assertSame('dynamic:99', (string) $router->handle($this->request('GET', 'http://localhost/items/99'))->getBody());
        $this->assertSame('dynamic:special', (string) $router->handle($this->request('GET', 'http://localhost/items/special'))->getBody());
        $this->assertSame('dynamic:special', (string) $router->handle($this->request('HEAD', 'http://localhost/items/special'))->getBody());
        $this->assertSame('post', (string) $router->handle($this->request('POST', 'http://localhost/items/special'))->getBody());
        $this->assertSame('any:value', (string) $router->handle($this->request('DELETE', 'http://localhost/any/value'))->getBody());
        $this->assertSame('page', (string) $router->handle($this->request('HEAD', 'http://localhost/page'))->getBody());

        $router->head('/page', fn (): ResponseInterface => $this->text('explicit-head'));
        $this->assertSame('explicit-head', (string) $router->handle($this->request('HEAD', 'http://localhost/page'))->getBody());
    }

    #[Test]
    public function invalidRouteDefinitionsAreRejected(): void
    {
        $router = new Router();

        foreach ([
            static fn () => $router->addRoute('', '/x', static fn () => new Response(200)),
            static fn () => $router->get('no-slash', static fn () => new Response(200)),
            static fn () => $router->get('/x/{', static fn () => new Response(200)),
            static fn () => $router->get('/x/{1bad}', static fn () => new Response(200)),
        ] as $case) {
            try {
                $case();
                $this->fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
