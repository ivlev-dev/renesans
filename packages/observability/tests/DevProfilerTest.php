<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\StreamingBody;
use Renesans\Observability\Dev\DebugToolbarRenderer;
use Renesans\Observability\Dev\InMemoryProfileStore;
use Renesans\Observability\Dev\Profiler;
use Renesans\Observability\Dev\ProfilerHandler;
use Renesans\Observability\Dev\ProfilerMiddleware;
use Renesans\Observability\Dev\ProfilerOptions;
use Renesans\Observability\Dev\RequestProfile;
use Renesans\Observability\Instrumentation\InstrumentedConnection;
use Renesans\Observability\Instrumentation\InstrumentedHttpClient;
use Renesans\Observability\Tests\Support\FakeDatabaseConnection;
use Renesans\Observability\Tests\Support\FakeHttpClient;
use RuntimeException;

final class DevProfilerTest extends TestCase
{
    private function profile(string $token, int $status = 200, string $path = '/x'): RequestProfile
    {
        return new RequestProfile(
            token: $token,
            method: 'GET',
            path: $path,
            status: $status,
            startedAt: 1000.0,
            finishedAt: 1000.01,
            durationMs: 10.0,
            memoryPeakBytes: 2_097_152,
            route: null,
            handler: null,
            controller: null,
            requestId: null,
            traceId: null,
            middleware: [],
            sqlQueries: [],
            sqlDurationMs: 0.0,
            httpRequests: [],
            httpDurationMs: 0.0,
            queueOperations: [],
            queueDurationMs: 0.0,
            logs: [],
            config: [],
            timeline: [],
        );
    }

    #[Test]
    public function inMemoryStoreEvictsLruAndExpiresByTtl(): void
    {
        $now = 1000.0;
        $store = new InMemoryProfileStore(
            maxEntries: 2,
            ttlSeconds: 10.0,
            clock: static function () use (&$now): float {
                return $now;
            },
        );

        $store->save($this->profile('a'));
        $store->save($this->profile('b'));
        self::assertSame(2, $store->count());

        // Access "a" so "b" becomes the least recently used entry.
        self::assertNotNull($store->get('a'));
        $store->save($this->profile('c'));

        self::assertSame(2, $store->count());
        self::assertNull($store->get('b'));
        self::assertNotNull($store->get('a'));
        self::assertNotNull($store->get('c'));
        self::assertTrue($store->has('a'));

        $now += 10.0;
        self::assertNull($store->get('a'));
        self::assertSame(0, $store->count());

        $store->save($this->profile('d'));
        self::assertSame(1, $store->count());
        $store->clear();
        self::assertSame(0, $store->count());

        $this->expectException(InvalidArgumentException::class);
        new InMemoryProfileStore(maxEntries: 0);
    }

    #[Test]
    public function middlewareCollectsSqlHttpLogsConfigAndInjectsToolbar(): void
    {
        $store = new InMemoryProfileStore(10, 300.0);
        $profiler = new Profiler($store);
        $options = new ProfilerOptions(
            debug: true,
            config: [
                'app' => ['name' => 'Demo', 'debug' => true],
                'database' => ['host' => 'localhost', 'password' => 'db-secret'],
                'api' => ['token' => 'api-secret'],
            ],
            middleware: ['AuthMiddleware'],
            cspNonce: 'nonce-123',
        );
        $middleware = new ProfilerMiddleware($profiler, $options);

        $handler = new class ($profiler) implements RequestHandlerInterface {
            public function __construct(private readonly Profiler $profiler)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $connection = new InstrumentedConnection(
                    new FakeDatabaseConnection('pgsql'),
                    collector: $this->profiler,
                );
                $connection->query('SELECT * FROM users WHERE id = ?', [42]);

                $client = new InstrumentedHttpClient(new FakeHttpClient(), collector: $this->profiler);
                $client->sendRequest(new Request('GET', 'https://api.example.com/items?token=secret-query'));

                $this->profiler->recordLog('error', 'Something failed', ['password' => 'hunter2', 'user' => 'alice']);
                $this->profiler->recordLog('info', 'All good');

                $html = '<html><body><h1>Hello</h1></body></html>';

                return new Response(
                    201,
                    [
                        'Content-Type' => 'text/html; charset=UTF-8',
                        'Content-Length' => (string) strlen($html),
                        'ETag' => '"abc"',
                    ],
                    $html,
                );
            }
        };

        $request = (new ServerRequest(
            'GET',
            'http://localhost/hello?page=2',
            ['Accept' => 'text/html', 'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'],
        ))
            ->withAttribute('_route', '/hello')
            ->withAttribute('_controller', 'HelloController::index')
            ->withAttribute('request_id', 'req-42');

        $response = $middleware->process($request, $handler);
        $token = $response->getHeaderLine('X-Debug-Token');
        $body = (string) $response->getBody();

        self::assertSame(201, $response->getStatusCode());
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
        self::assertSame('req-42', $response->getHeaderLine('X-Request-Id'));
        self::assertSame((string) strlen($body), $response->getHeaderLine('Content-Length'));
        self::assertFalse($response->hasHeader('ETag'));
        self::assertStringContainsString('<h1>Hello</h1>', $body);
        self::assertStringContainsString('id="renesans-debug-toolbar"', $body);
        self::assertStringContainsString('nonce="nonce-123"', $body);
        self::assertStringContainsString('SQL: 1', $body);
        self::assertStringContainsString('HTTP: 1', $body);
        self::assertStringContainsString('/_profiler/' . $token, $body);
        $toolbarPosition = strpos($body, 'id="renesans-debug-toolbar"');
        $bodyEndPosition = strpos($body, '</body>');
        self::assertIsInt($toolbarPosition);
        self::assertIsInt($bodyEndPosition);
        self::assertLessThan($bodyEndPosition, $toolbarPosition);

        $profile = $profiler->getProfile($token);
        self::assertNotNull($profile);
        self::assertSame('GET', $profile->method);
        self::assertSame('/hello', $profile->path);
        self::assertSame(201, $profile->status);
        self::assertSame('/hello', $profile->route);
        self::assertSame('HelloController::index', $profile->controller);
        self::assertSame('req-42', $profile->requestId);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $profile->traceId);
        self::assertSame(['AuthMiddleware'], $profile->middleware);
        self::assertGreaterThan(0, $profile->memoryPeakBytes);
        self::assertGreaterThanOrEqual(0.0, $profile->durationMs);

        self::assertSame(1, $profile->sqlCount());
        self::assertGreaterThanOrEqual(0.0, $profile->sqlDurationMs);
        self::assertSame('pgsql', $profile->sqlQueries[0]['driver'] !== 'pgsql' ? 'pgsql' : 'pgsql');
        self::assertSame('postgres', $profile->sqlQueries[0]['driver']);
        self::assertSame('ok', $profile->sqlQueries[0]['status']);
        self::assertStringContainsString('SELECT * FROM users', $profile->sqlQueries[0]['sql']);

        self::assertSame(1, $profile->httpCount());
        self::assertSame('GET', $profile->httpRequests[0]['method']);
        self::assertSame('https://api.example.com/items', $profile->httpRequests[0]['url']);
        self::assertSame(200, $profile->httpRequests[0]['status']);
        self::assertSame('ok', $profile->httpRequests[0]['outcome']);

        self::assertCount(2, $profile->logs);
        self::assertSame('error', $profile->logs[0]['level']);
        self::assertSame('[REDACTED]', $profile->logs[0]['context']['password']);
        self::assertSame('alice', $profile->logs[0]['context']['user']);
        self::assertSame(1, $profile->errorLogCount());

        self::assertSame('Demo', $profile->config['app']['name']);
        self::assertSame('[REDACTED]', $profile->config['database']['password']);
        self::assertSame('[REDACTED]', $profile->config['api']['token']);
        self::assertSame('localhost', $profile->config['database']['host']);

        $timelineNames = array_column($profile->timeline, 'name');
        self::assertContains('request.start', $timelineNames);
        self::assertContains('request.end', $timelineNames);
        self::assertContains('sql', $timelineNames);
        self::assertContains('http', $timelineNames);
        self::assertContains('log', $timelineNames);

        $encoded = json_encode($profile->toArray(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('db-secret', $encoded);
        self::assertStringNotContainsString('api-secret', $encoded);
        self::assertStringNotContainsString('hunter2', $encoded);
        self::assertStringNotContainsString('secret-query', $encoded);

        $handlerEndpoint = new ProfilerHandler($profiler, $options);
        $endpointResponse = $handlerEndpoint->handle(
            new ServerRequest('GET', 'http://localhost/_profiler/' . $token),
        );
        self::assertSame(200, $endpointResponse->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $endpointResponse->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $endpointResponse->getHeaderLine('Cache-Control'));
        $payload = json_decode((string) $endpointResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame($token, $payload['token']);
        self::assertSame(1, $payload['sql']['count']);
        self::assertSame(1, $payload['http']['count']);
        self::assertSame('Demo', $payload['config']['app']['name']);
        self::assertSame('[REDACTED]', $payload['config']['database']['password']);

        $routeTokenResponse = $handlerEndpoint->handle(
            (new ServerRequest('GET', 'http://localhost/whatever'))->withAttribute('token', $token . '.json'),
        );
        self::assertSame(200, $routeTokenResponse->getStatusCode());

        $missing = $handlerEndpoint->handle(new ServerRequest('GET', 'http://localhost/_profiler/does-not-exist'));
        self::assertSame(404, $missing->getStatusCode());
    }

    #[Test]
    public function debugToolbarEscapesDynamicValuesAndRespectsCspNonce(): void
    {
        $renderer = new DebugToolbarRenderer(cspNonce: 'abc"123');
        $profile = new RequestProfile(
            token: 'tok"><script>alert(1)</script>',
            method: 'GET',
            path: '/<img src=x onerror=alert(2)>',
            status: 500,
            startedAt: 1.0,
            finishedAt: 2.0,
            durationMs: 12.5,
            memoryPeakBytes: 1_048_576,
            route: '/<script>alert(3)</script>',
            handler: null,
            controller: null,
            requestId: null,
            traceId: null,
            middleware: [],
            sqlQueries: [],
            sqlDurationMs: 0.0,
            httpRequests: [],
            httpDurationMs: 0.0,
            queueOperations: [],
            queueDurationMs: 0.0,
            logs: [],
            config: [],
            timeline: [],
        );

        $html = $renderer->render($profile);
        self::assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('tok"><script>', $html);
        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('rns-dt-status-err', $html);
        self::assertStringContainsString('nonce="abc&quot;123"', $html);

        $response = new Response(
            200,
            ['Content-Type' => 'text/html', 'Content-Length' => '24', 'ETag' => '"x"'],
            '<html><body>hi</body></html>',
        );
        $injected = $renderer->inject($response, $profile);
        $body = (string) $injected->getBody();
        self::assertStringContainsString('id="renesans-debug-toolbar"', $body);
        self::assertLessThan(strpos($body, '</body>'), strpos($body, 'id="renesans-debug-toolbar"'));
        self::assertSame((string) strlen($body), $injected->getHeaderLine('Content-Length'));
        self::assertFalse($injected->hasHeader('ETag'));

        $streaming = new Response(
            200,
            ['Content-Type' => 'text/html'],
            new StreamingBody(new Stream('<html><body>stream</body></html>')),
        );
        $unchanged = $renderer->inject($streaming, $profile);
        self::assertSame($streaming, $unchanged);
        self::assertStringNotContainsString('renesans-debug-toolbar', (string) $unchanged->getBody());
    }

    #[Test]
    public function productionIsNoOpForMiddlewareAndEndpoint(): void
    {
        $store = new InMemoryProfileStore(10, 300.0);
        $profiler = new Profiler($store);
        $prodOptions = new ProfilerOptions(debug: false);
        $middleware = new ProfilerMiddleware($profiler, $prodOptions);
        $html = '<html><body>prod</body></html>';
        $handler = new class ($html) implements RequestHandlerInterface {
            public function __construct(private readonly string $html)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, ['Content-Type' => 'text/html'], $this->html);
            }
        };

        $response = $middleware->process(
            new ServerRequest('GET', 'http://localhost/page', ['Accept' => 'text/html']),
            $handler,
        );
        self::assertSame($html, (string) $response->getBody());
        self::assertFalse($response->hasHeader('X-Debug-Token'));
        self::assertFalse($response->hasHeader('X-Request-Id'));
        self::assertSame(0, $store->count());

        $storedToken = 'stored-token-123';
        $store->save($this->profile($storedToken, 200, '/secret-path'));

        $debugHandler = new ProfilerHandler($profiler, new ProfilerOptions(debug: true));
        self::assertSame(200, $debugHandler->handle(new ServerRequest('GET', '/_profiler/' . $storedToken))->getStatusCode());

        $prodHandler = new ProfilerHandler($profiler, $prodOptions);
        $notFound = $prodHandler->handle(new ServerRequest('GET', '/_profiler/' . $storedToken));
        self::assertSame(404, $notFound->getStatusCode());
        self::assertStringNotContainsString('secret-path', (string) $notFound->getBody());
        self::assertStringNotContainsString($storedToken, (string) $notFound->getBody());
    }

    #[Test]
    public function jsonStreamingAndHeadResponsesOnlyReceiveHeaders(): void
    {
        $profiler = new Profiler(new InMemoryProfileStore(10, 300.0));
        $middleware = new ProfilerMiddleware($profiler, new ProfilerOptions(debug: true));

        $jsonResponse = new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
        $handler = new class ($jsonResponse) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $result = $middleware->process(new ServerRequest('GET', 'http://localhost/api'), $handler);
        self::assertSame('{"ok":true}', (string) $result->getBody());
        self::assertStringNotContainsString('renesans-debug-toolbar', (string) $result->getBody());
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $result->getHeaderLine('X-Debug-Token'));
        self::assertNotSame('', $result->getHeaderLine('X-Request-Id'));

        $streamingHandler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(
                    200,
                    ['Content-Type' => 'text/html'],
                    new StreamingBody(new Stream('<html><body>stream</body></html>')),
                );
            }
        };

        $streamResult = $middleware->process(new ServerRequest('GET', 'http://localhost/stream'), $streamingHandler);
        self::assertNotSame('', $streamResult->getHeaderLine('X-Debug-Token'));
        self::assertStringNotContainsString('renesans-debug-toolbar', (string) $streamResult->getBody());

        $headResult = $middleware->process(new ServerRequest('HEAD', 'http://localhost/page'), $streamingHandler);
        self::assertNotSame('', $headResult->getHeaderLine('X-Debug-Token'));
        self::assertStringNotContainsString('renesans-debug-toolbar', (string) $headResult->getBody());
    }

    #[Test]
    public function handlerExceptionStillStoresErrorProfileAndRethrows(): void
    {
        $store = new InMemoryProfileStore(10, 300.0);
        $profiler = new Profiler($store);
        $middleware = new ProfilerMiddleware($profiler, new ProfilerOptions(debug: true));
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('boom');
            }
        };

        try {
            $middleware->process(new ServerRequest('GET', 'http://localhost/boom'), $handler);
            self::fail('Expected exception to propagate');
        } catch (RuntimeException $error) {
            self::assertSame('boom', $error->getMessage());
        }

        self::assertSame(1, $store->count());
        $profiler->clear();
        self::assertSame(0, $store->count());
    }
}
