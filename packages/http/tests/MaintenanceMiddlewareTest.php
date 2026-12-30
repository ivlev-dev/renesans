<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Maintenance\MaintenanceMiddleware;
use Renesans\Http\Maintenance\MaintenanceMode;
use Renesans\Http\Maintenance\MaintenanceOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;

require_once __DIR__ . '/HttpTestCase.php';

final class MaintenanceMiddlewareTest extends HttpTestCase
{
    private function handler(): RequestHandlerInterface
    {
        return new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, ['Content-Type' => 'text/plain'], 'ok');
            }
        };
    }

    /**
     * @param array<string, mixed> $serverParams
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    private function request(
        string $uri = '/app',
        array $headers = [],
        array $serverParams = ['REMOTE_ADDR' => '203.0.113.10'],
        array $cookies = [],
    ): ServerRequestInterface {
        $request = new ServerRequest('GET', $uri, $headers, null, '1.1', $serverParams);

        if ($cookies !== []) {
            $request = $request->withCookieParams($cookies);
        }

        return $request;
    }

    #[Test]
    public function maintenanceDisabledPassesRequestThrough(): void
    {
        $middleware = new MaintenanceMiddleware(new MaintenanceMode(false));
        $response = $middleware->process($this->request(), $this->handler());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ok', (string) $response->getBody());
    }

    #[Test]
    public function enabledReturns503WithRetryAfterNoStoreAndProblemJson(): void
    {
        $middleware = new MaintenanceMiddleware(
            new MaintenanceMode(true),
            new MaintenanceOptions(retryAfter: 120),
        );

        $response = $middleware->process(
            $this->request('/app', ['Accept' => 'application/json']),
            $this->handler(),
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('120', $response->getHeaderLine('Retry-After'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(503, $payload['status']);
        self::assertSame('Service Unavailable', $payload['title']);
        self::assertSame('about:blank', $payload['type']);
        self::assertArrayHasKey('detail', $payload);
    }

    #[Test]
    public function retryAfterSupportsHttpDateAndHtmlIsEscaped(): void
    {
        $options = new MaintenanceOptions(
            retryAfter: '2030-01-02 03:04:05 UTC',
            title: '<b>Maintenance</b>',
            message: 'Down <script>alert(1)</script>',
        );
        $middleware = new MaintenanceMiddleware(new MaintenanceMode(true), $options);
        $response = $middleware->process(
            $this->request('/app', ['Accept' => 'text/html']),
            $this->handler(),
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(
            gmdate('D, d M Y H:i:s', strtotime('2030-01-02 03:04:05 UTC')) . ' GMT',
            $response->getHeaderLine('Retry-After'),
        );
        self::assertSame('text/html; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        $body = (string) $response->getBody();
        self::assertStringContainsString('&lt;b&gt;Maintenance&lt;/b&gt;', $body);
        self::assertStringContainsString('Down &lt;script&gt;alert(1)&lt;/script&gt;', $body);
        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
    }

    #[Test]
    public function bypassesAllowlistedIpAndCidrIncludingTrustedProxyChain(): void
    {
        $options = new MaintenanceOptions(
            allowIps: ['127.0.0.1', '10.0.0.0/8', '2001:db8::/32'],
            trustedProxies: ['192.0.2.10'],
        );
        $middleware = new MaintenanceMiddleware(new MaintenanceMode(true), $options);

        $exact = $middleware->process(
            $this->request('/app', serverParams: ['REMOTE_ADDR' => '127.0.0.1']),
            $this->handler(),
        );
        self::assertSame(200, $exact->getStatusCode());

        $cidr = $middleware->process(
            $this->request('/app', serverParams: ['REMOTE_ADDR' => '10.25.30.40']),
            $this->handler(),
        );
        self::assertSame(200, $cidr->getStatusCode());

        $ipv6 = $middleware->process(
            $this->request('/app', serverParams: ['REMOTE_ADDR' => '2001:db8::1234']),
            $this->handler(),
        );
        self::assertSame(200, $ipv6->getStatusCode());

        $proxied = $middleware->process(
            $this->request(
                '/app',
                ['X-Forwarded-For' => '198.51.100.20, 10.1.2.3'],
                ['REMOTE_ADDR' => '192.0.2.10'],
            ),
            $this->handler(),
        );
        self::assertSame(200, $proxied->getStatusCode());

        $untrustedProxy = $middleware->process(
            $this->request(
                '/app',
                ['X-Forwarded-For' => '10.1.2.3'],
                ['REMOTE_ADDR' => '203.0.113.10'],
            ),
            $this->handler(),
        );
        self::assertSame(503, $untrustedProxy->getStatusCode());
    }

    #[Test]
    public function bypassesValidSecretViaHeaderQueryAndCookieButNotWrongSecret(): void
    {
        $options = new MaintenanceOptions(
            secret: 'top-secret',
            secretHeader: 'X-Maintenance-Secret',
            secretQuery: 'maintenance_secret',
            secretCookie: 'maintenance_secret',
        );
        $middleware = new MaintenanceMiddleware(new MaintenanceMode(true), $options);

        $header = $middleware->process(
            $this->request('/app', ['X-Maintenance-Secret' => 'top-secret']),
            $this->handler(),
        );
        self::assertSame(200, $header->getStatusCode());

        $query = $middleware->process(
            $this->request('/app?maintenance_secret=top-secret'),
            $this->handler(),
        );
        self::assertSame(200, $query->getStatusCode());

        $cookie = $middleware->process(
            $this->request('/app', cookies: ['maintenance_secret' => 'top-secret']),
            $this->handler(),
        );
        self::assertSame(200, $cookie->getStatusCode());

        $wrong = $middleware->process(
            $this->request('/app', ['X-Maintenance-Secret' => 'wrong-secret']),
            $this->handler(),
        );
        self::assertSame(503, $wrong->getStatusCode());

        $wrongQuery = $middleware->process(
            $this->request('/app?maintenance_secret=wrong-secret'),
            $this->handler(),
        );
        self::assertSame(503, $wrongQuery->getStatusCode());

        $noSecretConfigured = new MaintenanceMiddleware(
            new MaintenanceMode(true),
            new MaintenanceOptions(secret: null),
        );
        $attempt = $noSecretConfigured->process(
            $this->request('/app', ['X-Maintenance-Secret' => '']),
            $this->handler(),
        );
        self::assertSame(503, $attempt->getStatusCode());
    }

    #[Test]
    public function bypassesHealthAndExceptedPathsByPathOrRoute(): void
    {
        $options = new MaintenanceOptions(exceptPaths: ['/health', '/health/*', '/status/*', '/exact']);
        $middleware = new MaintenanceMiddleware(new MaintenanceMode(true), $options);

        foreach (['/health', '/health/live', '/status/ready', '/exact'] as $path) {
            $response = $middleware->process($this->request($path), $this->handler());
            self::assertSame(200, $response->getStatusCode(), $path);
        }

        $routeRequest = $this->request('/anything')->withAttribute('_route', '/health/ready');
        self::assertSame(200, $middleware->process($routeRequest, $this->handler())->getStatusCode());

        $blocked = $middleware->process($this->request('/status'), $this->handler());
        self::assertSame(503, $blocked->getStatusCode());

        $other = $middleware->process($this->request('/app'), $this->handler());
        self::assertSame(503, $other->getStatusCode());

        foreach ([
            '/health/../admin',
            '/health/%2e%2e/admin',
            '/health/..%2Fadmin',
            '/health/%2e%2e%2fadmin',
            '/health/..',
            '/health/%2e%2e/',
        ] as $path) {
            $blockedPath = $middleware->process($this->request($path), $this->handler());
            self::assertSame(503, $blockedPath->getStatusCode(), $path);
        }
    }

    #[Test]
    public function normalizedSuspiciousPathsCannotBypassMaintenanceThroughRouter(): void
    {
        $server = $this->startHttpServer();
        $server->use(new MaintenanceMiddleware(new MaintenanceMode(true)));
        $router = new \Renesans\Http\Router();
        $router->get('/admin', static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'admin'));
        $router->get('/health/live', static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'health'));
        $server->setHandler($router);

        $this->inCoroutine(function () use ($server): void {
            foreach (['/health/../admin', '/health/%2e%2e/admin', '/health/..%2Fadmin'] as $path) {
                $response = $this->httpRequest($server, 'GET', $path);
                self::assertSame(503, $response->status, $path);
            }

            $health = $this->httpRequest($server, 'GET', '/health/live');
            self::assertSame(200, $health->status);
        });
    }

    #[Test]
    public function flagFileAndResolverControlMaintenanceState(): void
    {
        $flag = sys_get_temp_dir() . '/renesans-maintenance-' . bin2hex(random_bytes(8));
        @unlink($flag);

        try {
            $mode = MaintenanceMode::fromFlagFile($flag);
            self::assertFalse($mode->isEnabled());

            $mode->enable();
            self::assertFileExists($flag);
            self::assertTrue($mode->isEnabled());

            $middleware = new MaintenanceMiddleware($mode);
            self::assertSame(503, $middleware->process($this->request(), $this->handler())->getStatusCode());

            $mode->disable();
            self::assertFileDoesNotExist($flag);
            self::assertFalse($mode->isEnabled());
            self::assertSame(200, $middleware->process($this->request(), $this->handler())->getStatusCode());
        } finally {
            @unlink($flag);
        }

        $enabled = false;
        $resolved = MaintenanceMode::fromResolver(static function () use (&$enabled): bool {
            return $enabled;
        });
        self::assertFalse($resolved->isEnabled());
        $enabled = true;
        self::assertTrue($resolved->isEnabled());
    }

    #[Test]
    public function upgradeRequestsAreRejectedUnlessExcepted(): void
    {
        $middleware = new MaintenanceMiddleware(new MaintenanceMode(true));
        $upgrade = $this->request('/ws', ['Upgrade' => 'websocket', 'Connection' => 'Upgrade']);

        self::assertSame(503, $middleware->process($upgrade, $this->handler())->getStatusCode());

        $healthUpgrade = $this->request('/health/live', ['Upgrade' => 'websocket', 'Connection' => 'Upgrade']);
        self::assertSame(200, $middleware->process($healthUpgrade, $this->handler())->getStatusCode());
    }

    #[Test]
    public function middlewareWorksInHttpServerPipeline(): void
    {
        $server = $this->startHttpServer();
        $server->use(new MaintenanceMiddleware(
            new MaintenanceMode(true),
            new MaintenanceOptions(secret: 'let-me-in'),
        ));
        $server->setHandler(static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'app'));

        $this->inCoroutine(function () use ($server): void {
            $allowed = $this->httpRequest($server, 'GET', '/app', ['X-Maintenance-Secret' => 'let-me-in']);
            self::assertSame(200, $allowed->status);
            self::assertSame('app', $allowed->body);

            $blocked = $this->httpRequest($server, 'GET', '/app', ['X-Maintenance-Secret' => 'wrong']);
            self::assertSame(503, $blocked->status);
            self::assertSame('no-store', $blocked->getHeader('Cache-Control'));
            self::assertNotNull($blocked->getHeader('Retry-After'));
        });
    }
}
