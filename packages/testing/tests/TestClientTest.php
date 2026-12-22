<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;
use Renesans\Session\Session;
use Renesans\Testing\RequestBuilder;
use Renesans\Testing\TestClient;
use Renesans\Testing\TestClock;
use Renesans\Testing\Tests\Support\HeaderMiddleware;
use Renesans\Testing\TestUser;
use RuntimeException;

final class TestClientTest extends TestCase
{
    #[Test]
    public function itSendsGetPostJsonPutPatchDeleteAndRawRequests(): void
    {
        $captured = [];
        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
                $captured[] = $request;

                return new Response(
                    200,
                    ['Content-Type' => 'application/json', 'X-Request-Method' => $request->getMethod()],
                    json_encode([
                        'method' => $request->getMethod(),
                        'path' => $request->getUri()->getPath(),
                        'query' => $request->getQueryParams(),
                        'body' => (string) $request->getBody(),
                        'parsed' => $request->getParsedBody(),
                        'remote' => $request->getServerParams()['REMOTE_ADDR'] ?? null,
                    ]) ?: '{}',
                );
            },
            baseUri: 'http://localhost',
        );

        $get = $client->get('/users?page=1');
        self::assertSame(200, $get->status());
        self::assertSame('GET', $get->header('X-Request-Method'));
        self::assertSame('1', $get->json('query.page'));

        $post = $client->post('/users', ['name' => 'Alice', 'roles' => ['admin']]);
        self::assertSame('POST', $post->json('method'));
        self::assertSame('name=Alice&roles%5B0%5D=admin', $post->json('body'));
        self::assertSame(['name' => 'Alice', 'roles' => ['admin']], $post->json('parsed'));
        self::assertSame('127.0.0.1', $post->json('remote'));

        $json = $client->json('POST', '/api/users', ['name' => 'Bob', 'active' => true]);
        self::assertSame('{"name":"Bob","active":true}', $json->json('body'));
        self::assertSame(['name' => 'Bob', 'active' => true], $json->json('parsed'));
        self::assertSame('application/json', $captured[2]->getHeaderLine('Content-Type'));

        $postJson = $client->postJson('/api/other', ['x' => 1]);
        self::assertSame('POST', $postJson->json('method'));
        self::assertSame('{"x":1}', $postJson->json('body'));

        $put = $client->put('/raw', 'raw-body', ['Content-Type' => 'text/plain']);
        self::assertSame('raw-body', $put->json('body'));

        $patch = $client->patch('/patch', ['field' => 'value']);
        self::assertSame('field=value', $patch->json('body'));

        $delete = $client->delete('/items/1');
        self::assertSame('', $delete->json('body'));
        self::assertFalse($captured[count($captured) - 1]->hasHeader('Content-Type'));

        $request = $client->request('OPTIONS', '/options', '', ['X-Option' => 'yes'], ['session' => 'abc'], ['REMOTE_ADDR' => '10.0.0.9']);
        self::assertSame('OPTIONS', $request->json('method'));
        self::assertSame('10.0.0.9', $request->json('remote'));
        self::assertSame('abc', $captured[count($captured) - 1]->getCookieParams()['session']);
        self::assertSame('yes', $captured[count($captured) - 1]->getHeaderLine('X-Option'));

        $head = $client->head('/head');
        self::assertSame(200, $head->status());
        self::assertSame('HEAD', $captured[count($captured) - 1]->getMethod());
    }

    #[Test]
    public function itAppliesDefaultHeadersAndPerRequestOverrides(): void
    {
        $captured = null;
        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
                $captured = $request;

                return new Response(200, [], 'ok');
            },
            baseUri: 'http://localhost',
        );
        $client
            ->withHeaders(['Accept' => 'application/json', 'X-Default' => 'one'])
            ->withHeader('X-Added', 'yes')
            ->withoutHeader('X-Default')
            ->withServerParam('REMOTE_ADDR', '203.0.113.5');

        $client->get('/path', ['Accept' => 'text/plain', 'X-One-Off' => 'value']);

        self::assertNotNull($captured);
        self::assertSame('text/plain', $captured->getHeaderLine('Accept'));
        self::assertSame('yes', $captured->getHeaderLine('X-Added'));
        self::assertFalse($captured->hasHeader('X-Default'));
        self::assertSame('value', $captured->getHeaderLine('X-One-Off'));
        self::assertSame('203.0.113.5', $captured->getServerParams()['REMOTE_ADDR']);
    }

    #[Test]
    public function itPersistsMultipleSetCookiesAndRespectsPathAndSecureAttributes(): void
    {
        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request): ResponseInterface {
                if ($request->getUri()->getPath() === '/set') {
                    return new Response(200, [
                        'Set-Cookie' => [
                            'a=1; Path=/; HttpOnly',
                            'b=hello%20world; Path=/app',
                            'secure=yes; Path=/; Secure',
                        ],
                    ], 'set');
                }

                if ($request->getUri()->getPath() === '/delete') {
                    return new Response(200, [
                        'Set-Cookie' => ['a=; Path=/; Max-Age=0'],
                    ], 'deleted');
                }

                return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'header' => $request->getHeaderLine('Cookie'),
                    'params' => $request->getCookieParams(),
                ]) ?: '{}');
            },
            baseUri: 'http://localhost',
        );

        $set = $client->get('/set');
        self::assertSame(3, count($set->cookies()));
        self::assertSame('hello world', $set->cookie('b')?->value);

        $echo = $client->get('/app/echo');
        self::assertSame('1', $echo->json('params.a'));
        self::assertSame('hello world', $echo->json('params.b'));
        self::assertArrayNotHasKey('secure', $echo->json('params'));
        $header = $echo->json('header');
        self::assertIsString($header);
        self::assertStringContainsString('a=1', $header);
        self::assertStringContainsString('b=hello%20world', $header);
        self::assertStringNotContainsString('secure', $header);

        $httpsEcho = $client->get('https://localhost/app/echo');
        self::assertSame('yes', $httpsEcho->json('params.secure'));
        $httpsHeader = $httpsEcho->json('header');
        self::assertIsString($httpsHeader);
        self::assertStringContainsString('a=1', $httpsHeader);
        self::assertStringContainsString('b=hello%20world', $httpsHeader);
        self::assertStringContainsString('secure=yes', $httpsHeader);

        $outsidePath = $client->get('/echo');
        self::assertSame('1', $outsidePath->json('params.a'));
        self::assertArrayNotHasKey('b', $outsidePath->json('params'));

        $client->get('/delete');
        $afterDelete = $client->get('/app/echo');
        self::assertArrayNotHasKey('a', $afterDelete->json('params'));
        self::assertSame('hello world', $afterDelete->json('params.b'));

        self::assertCount(2, $client->cookies());
        self::assertSame('hello world', $client->cookie('b')?->value);
        self::assertNull($client->cookie('a'));

        $client->clearCookies();
        self::assertSame([], $client->cookies());
        self::assertSame('', $client->get('/app/echo')->json('header'));
    }

    #[Test]
    public function itSeedsCookiesOverwritesAndExpiresThemWithClock(): void
    {
        $clock = new TestClock(1000);
        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request): ResponseInterface {
                $path = $request->getUri()->getPath();

                if ($path === '/set') {
                    return new Response(200, [
                        'Set-Cookie' => [
                            'temp=1; Path=/; Max-Age=10',
                            'fixed=one; Path=/',
                        ],
                    ]);
                }

                if ($path === '/overwrite') {
                    return new Response(200, [
                        'Set-Cookie' => ['fixed=two; Path=/'],
                    ]);
                }

                return new Response(200, [], json_encode($request->getCookieParams()) ?: '{}');
            },
            baseUri: 'http://localhost',
            clock: $clock,
        );

        $client->withCookies(['seeded' => 'value']);
        $client->withCookie('manual', 'other');
        self::assertSame('value', $client->cookie('seeded')?->value);
        self::assertSame('other', $client->cookie('manual')?->value);

        $first = $client->get('/echo');
        self::assertSame('value', $first->json('seeded'));
        self::assertSame('other', $first->json('manual'));

        $client->get('/set');
        $client->get('/overwrite');
        $second = $client->get('/echo');
        self::assertSame('1', $second->json('temp'));
        self::assertSame('two', $second->json('fixed'));

        $clock->advance(11);
        $third = $client->get('/echo');
        self::assertArrayNotHasKey('temp', $third->json());
        self::assertSame('two', $third->json('fixed'));
        self::assertNull($client->cookie('temp'));
    }

    #[Test]
    public function itCapturesCsrfTokenAfterCsrfEndpointAndAttachesItToUnsafeRequests(): void
    {
        $endpointCalls = 0;
        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request) use (&$endpointCalls): ResponseInterface {
                $path = $request->getUri()->getPath();

                if ($path === '/auth/csrf') {
                    $endpointCalls++;

                    return new Response(200, ['Content-Type' => 'application/json'], '{"token":"token-123"}');
                }

                if ($path === '/submit') {
                    if ($request->getHeaderLine('X-CSRF-Token') !== 'token-123') {
                        return new Response(403, [], 'bad token');
                    }

                    return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
                }

                return new Response(200, [], 'ok');
            },
            baseUri: 'http://localhost',
            csrfEndpoint: '/auth/csrf',
        );

        self::assertNull($client->csrfToken());
        self::assertSame(403, $client->post('/submit')->status());
        self::assertSame(0, $endpointCalls);

        $csrf = $client->get('/auth/csrf');
        self::assertSame('token-123', $csrf->json('token'));
        self::assertSame('token-123', $client->csrfToken());

        $ok = $client->post('/submit', ['field' => 'value']);
        self::assertSame(200, $ok->status());
        $lastRequest = $client->lastRequest();
        self::assertNotNull($lastRequest);
        self::assertSame('token-123', $lastRequest->getHeaderLine('X-CSRF-Token'));
        self::assertSame('POST', $lastRequest->getMethod());

        $override = $client->post('/submit', [], ['X-CSRF-Token' => 'manual']);
        self::assertSame(403, $override->status());
        $overrideRequest = $client->lastRequest();
        self::assertNotNull($overrideRequest);
        self::assertSame('manual', $overrideRequest->getHeaderLine('X-CSRF-Token'));
    }

    #[Test]
    public function itAutoFetchesCsrfTokenWhenEnabled(): void
    {
        $endpointCalls = 0;
        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request) use (&$endpointCalls): ResponseInterface {
                if ($request->getUri()->getPath() === '/auth/csrf') {
                    $endpointCalls++;

                    return new Response(200, ['Content-Type' => 'application/json'], '{"data":{"csrfToken":"auto-token"}}');
                }

                if ($request->getUri()->getPath() === '/submit') {
                    if ($request->getHeaderLine('X-CSRF-Token') !== 'auto-token') {
                        return new Response(403, [], 'bad token');
                    }

                    return new Response(200, [], json_encode([
                        'body' => (string) $request->getBody(),
                        'method' => $request->getMethod(),
                    ]) ?: '{}');
                }

                return new Response(200, [], 'ok');
            },
            baseUri: 'http://localhost',
            csrfEndpoint: '/auth/csrf',
            autoCsrf: true,
        );

        $response = $client->post('/submit', ['field' => 'value']);

        self::assertSame(200, $response->status());
        self::assertSame(1, $endpointCalls);
        self::assertSame('auto-token', $client->csrfToken());
        self::assertSame('field=value', $response->json('body'));
        $lastRequest = $client->lastRequest();
        self::assertNotNull($lastRequest);
        self::assertSame('POST', $lastRequest->getMethod());
        self::assertSame('auto-token', $lastRequest->getHeaderLine('X-CSRF-Token'));

        self::assertSame(200, $client->put('/submit', ['x' => 1])->status());
        self::assertSame(1, $endpointCalls);
    }

    #[Test]
    public function itSupportsCustomCsrfHeaderHtmlExtractionAndManualToken(): void
    {
        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request): ResponseInterface {
                if ($request->getUri()->getPath() === '/csrf-meta') {
                    return new Response(200, ['Content-Type' => 'text/html'], '<meta name="csrf-token" content="meta-token">');
                }

                if ($request->getUri()->getPath() === '/check') {
                    if ($request->getHeaderLine('X-XSRF-Token') !== 'meta-token') {
                        return new Response(403, [], 'bad token');
                    }

                    return new Response(200, [], 'ok');
                }

                if ($request->getUri()->getPath() === '/check-manual') {
                    if ($request->getHeaderLine('X-CSRF-Token') !== 'manual-token') {
                        return new Response(403, [], 'bad token');
                    }

                    return new Response(200, [], 'ok');
                }

                return new Response(200, [], 'ok');
            },
            baseUri: 'http://localhost',
        );
        $client->withCsrf('/csrf-meta', 'X-XSRF-Token', true);

        self::assertSame(200, $client->post('/check')->status());
        self::assertSame('meta-token', $client->csrfToken());
        self::assertSame(200, $client->post('/check', ['a' => 1])->status());
        self::assertSame('X-XSRF-Token', $client->csrfHeader());

        $manual = TestClient::fromHandler(
            static fn (ServerRequestInterface $request): ResponseInterface => new Response(
                $request->getHeaderLine('X-CSRF-Token') === 'manual-token' ? 200 : 403,
                [],
                'result',
            ),
            baseUri: 'http://localhost',
        )->withCsrfToken('manual-token');

        self::assertSame(200, $manual->delete('/anything')->status());
        self::assertSame('manual-token', $manual->csrfToken());

        $headerClient = TestClient::fromHandler(
            static function (ServerRequestInterface $request): ResponseInterface {
                if ($request->getUri()->getPath() === '/csrf-header') {
                    return new Response(200, ['X-CSRF-Token' => 'header-token']);
                }

                return new Response(
                    $request->getHeaderLine('X-CSRF-Token') === 'header-token' ? 200 : 403,
                );
            },
            baseUri: 'http://localhost',
            csrfEndpoint: '/csrf-header',
            autoCsrf: true,
        );

        self::assertSame(200, $headerClient->patch('/target', ['a' => 1])->status());
        self::assertSame('header-token', $headerClient->csrfToken());
    }

    #[Test]
    public function itBuildsFromRouterAndHandlesRouterParameters(): void
    {
        $router = new Router();
        $router->get('/hello/{name}', static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'application/json'],
            json_encode(['hello' => $request->getAttribute('name')]) ?: '{}',
        ));
        $client = TestClient::fromRouter($router, baseUri: 'http://localhost');

        $response = $client->get('/hello/World');

        self::assertSame(200, $response->status());
        self::assertSame('World', $response->json('hello'));
        self::assertSame(404, $client->get('/missing')->status());
        self::assertSame(405, $client->postJson('/hello/World', [])->status());
    }

    #[Test]
    public function itBuildsFromApplicationUsingConfiguredHandlerAndMiddleware(): void
    {
        $router = new Router();
        $router->get('/app', static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'application/json'], '{"app":true}'));
        $middleware = new HeaderMiddleware('X-App-Middleware', 'active');
        $app = new Application(
            sys_get_temp_dir() . '/renesans-testing-app-' . bin2hex(random_bytes(6)),
            Config::fromArray([
                'http' => [
                    'handler' => Router::class,
                    'middleware' => [HeaderMiddleware::class],
                ],
            ]),
        );
        $app->getContainer()->value(Router::class, $router);
        $app->getContainer()->value(HeaderMiddleware::class, $middleware);

        try {
            $client = TestClient::fromApplication($app, baseUri: 'http://localhost');
            $response = $client->get('/app');

            self::assertTrue($app->isBooted());
            self::assertSame(200, $response->status());
            self::assertSame('true', $response->json('app') === true ? 'true' : 'false');
            self::assertSame('active', $response->header('X-App-Middleware'));

            $extra = TestClient::fromApplication(
                $app,
                [new HeaderMiddleware('X-Extra', 'yes')],
                baseUri: 'http://localhost',
            );
            $withExtra = $extra->get('/app');
            self::assertSame('active', $withExtra->header('X-App-Middleware'));
            self::assertSame('yes', $withExtra->header('X-Extra'));
        } finally {
            $app->shutdown();
        }
    }

    #[Test]
    public function itRewindsBodyBetweenRepeatedSendsAndExposesLastResponse(): void
    {
        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request): ResponseInterface {
                $contents = $request->getBody()->getContents();

                return new Response(200, ['Content-Type' => 'text/plain'], $contents);
            },
            baseUri: 'http://localhost',
        );

        $psrRequest = new ServerRequest(
            'POST',
            'http://localhost/echo',
            ['Content-Type' => 'text/plain'],
            'repeat-me',
        );

        $first = $client->sendRequest($psrRequest);
        $second = $client->sendRequest($psrRequest);
        self::assertSame('repeat-me', $first->body());
        self::assertSame('repeat-me', $second->body());
        self::assertSame($second, $client->lastResponse());
        self::assertSame($psrRequest->getMethod(), $client->lastRequest()?->getMethod());

        $builder = (new RequestBuilder('POST', '/echo', 'http://localhost'))
            ->withJson(['value' => 1]);
        $firstBody = $client->send($builder)->body();
        self::assertSame('{"value":1}', $firstBody);
        $secondBody = $client->send($builder)->body();
        self::assertSame($firstBody, $secondBody);
    }

    #[Test]
    public function itSupportsAttributeSessionAndLoginAsFallback(): void
    {
        $session = new Session('session-id');
        $session->set('keep', 'value');
        $user = TestUser::create('u-1', 'password', ['admin']);
        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $session = $request->getAttribute(Session::class);
                $seen = $session instanceof Session ? $session->all() : [];

                return new Response(200, [], 'ok');
            },
            baseUri: 'http://localhost',
        );

        $client->withSession($session)->loginAs($user);
        $client->get('/check');

        self::assertSame(['keep' => 'value', 'auth.user_id' => 'u-1'], $seen);

        $client->asUser(TestUser::create('u-2'));
        $client->get('/check');
        self::assertSame('u-2', $seen['auth.user_id']);

        $implicit = TestClient::fromHandler(
            static function (ServerRequestInterface $request) use (&$implicitSeen): ResponseInterface {
                $session = $request->getAttribute(Session::class);
                $implicitSeen = $session instanceof Session ? $session->get('auth.user_id') : null;

                return new Response(200, [], 'ok');
            },
            baseUri: 'http://localhost',
        );
        $implicit->loginAs(TestUser::create('u-3'))->get('/');
        self::assertSame('u-3', $implicitSeen);
    }

    #[Test]
    public function itLetsExplicitRequestCookiesOverrideJarCookies(): void
    {
        $client = TestClient::fromHandler(
            static fn (ServerRequestInterface $request): ResponseInterface => new Response(
                200,
                [],
                json_encode($request->getCookieParams()) ?: '{}',
            ),
            baseUri: 'http://localhost',
        );
        $client->withCookie('session', 'jar-value');
        $client->withCookie('theme', 'dark');

        $response = $client->get('/echo', ['Cookie' => 'session=explicit-value']);
        self::assertSame('explicit-value', $response->json('session'));
        self::assertSame('dark', $response->json('theme'));
        $lastRequest = $client->lastRequest();
        self::assertNotNull($lastRequest);
        $cookieHeader = $lastRequest->getHeaderLine('Cookie');
        self::assertStringContainsString('session=explicit-value', $cookieHeader);
        self::assertStringContainsString('theme=dark', $cookieHeader);
    }

    #[Test]
    public function itExtractsCsrfFromJsonWithLeadingWhitespaceAndIgnoresNonJsonHtmlBodies(): void
    {
        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request): ResponseInterface {
                $path = $request->getUri()->getPath();

                if ($path === '/csrf-json') {
                    return new Response(200, ['Content-Type' => 'application/json'], " \n\t{\"data\":{\"token\":\"json-token\"}}");
                }

                if ($path === '/csrf-html') {
                    return new Response(200, ['Content-Type' => 'text/html'], "<form><input name=\"_token\" value=\"html-token\"></form>");
                }

                return new Response(
                    $request->getHeaderLine('X-CSRF-Token') !== '' ? 200 : 403,
                );
            },
            baseUri: 'http://localhost',
            csrfEndpoint: '/csrf-json',
        );
        $client->withCsrfToken(null);
        $client->get('/csrf-json');
        self::assertSame('json-token', $client->csrfToken());

        $htmlClient = TestClient::fromHandler(
            static function (ServerRequestInterface $request): ResponseInterface {
                if ($request->getUri()->getPath() === '/csrf-html') {
                    return new Response(200, ['Content-Type' => 'text/html'], "<form><input name=\"_token\" value=\"html-token\"></form>");
                }

                return new Response(
                    $request->getHeaderLine('X-CSRF-Token') === 'html-token' ? 200 : 403,
                );
            },
            baseUri: 'http://localhost',
            csrfEndpoint: '/csrf-html',
            autoCsrf: true,
        );

        self::assertSame(200, $htmlClient->post('/submit')->status());
        self::assertSame('html-token', $htmlClient->csrfToken());
        self::assertSame(200, $client->post('/submit')->status());
    }

    #[Test]
    public function itRejectsInvalidConfigurationAndUsage(): void
    {
        $handler = static fn (): ResponseInterface => new Response(200);

        foreach ([
            static fn () => new TestClient($handler, baseUri: ''),
            static fn () => new TestClient($handler, csrfHeader: 'Bad Header'),
            static fn () => new TestClient($handler, csrfEndpoint: 'no-slash'),
            static fn () => new TestClient($handler, csrfEndpoint: ''),
        ] as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $client = new TestClient($handler);
        try {
            $client->withCookie('name');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $client->withCsrf('/csrf', 'Bad Header');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $client->withRememberCookie(TestUser::create());
            self::fail('Expected RuntimeException');
        } catch (RuntimeException) {
            self::addToAssertionCount(1);
        }
    }
}
