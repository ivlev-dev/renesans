<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Security;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Bindings\Observability\ObservabilityServiceProvider;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\Exception\ObservabilityException;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Metrics\PrometheusHandler;
use Renesans\Observability\Security\EndpointAccessMiddleware;
use Renesans\Observability\Security\EndpointAccessOptions;
use Renesans\Observability\Security\EndpointAccessPolicy;
use Renesans\Observability\Tests\Support\RequestHandlerSpy;

final class EndpointAccessTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            foreach (glob($path . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }

            @rmdir($path);
        }

        $this->paths = [];
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-access-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config = []): Application
    {
        $app = new Application($this->tempDirectory(), new Config($config), new Env());
        $app->register(new ObservabilityServiceProvider());
        $app->boot();

        return $app;
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private function request(string $path, array $headers = [], string $remote = '127.0.0.1'): ServerRequest
    {
        return new ServerRequest('GET', $path, $headers, null, '1.1', ['REMOTE_ADDR' => $remote]);
    }

    #[Test]
    public function failClosedPolicyDeniesProtectedEndpointsAndAllowsOtherPaths(): void
    {
        $policy = new EndpointAccessPolicy(new EndpointAccessOptions());

        foreach (['/metrics', '/health', '/health/live', '/health/ready'] as $path) {
            $denied = $policy->enforce($this->request($path));
            self::assertNotNull($denied, $path);
            self::assertSame(403, $denied->getStatusCode());
            self::assertSame('no-store', $denied->getHeaderLine('Cache-Control'));
            self::assertSame('{"error":"forbidden"}', (string) $denied->getBody());
        }

        self::assertNull($policy->enforce($this->request('/orders')));
        self::assertTrue($policy->isProtectedPath('/health/ready'));
        self::assertFalse($policy->isProtectedPath('/orders'));
    }

    #[Test]
    public function explicitPublicOptInAllowsAllEndpointsAndPaths(): void
    {
        $policy = new EndpointAccessPolicy(new EndpointAccessOptions(public: true));

        self::assertNull($policy->enforce($this->request('/metrics')));
        self::assertNull($policy->enforce($this->request('/health/live')));
        self::assertFalse($policy->isProtectedPath('/metrics'));
    }

    #[Test]
    public function publicPathsAllowLivenessWhileReadinessRemainsProtected(): void
    {
        $policy = new EndpointAccessPolicy(new EndpointAccessOptions(publicPaths: ['/health/live']));
        $liveness = new LivenessHandler($policy);
        $readiness = new ReadinessHandler(new HealthRegistry(), false, false, $policy);

        self::assertSame(200, $liveness->handle($this->request('/health/live'))->getStatusCode());
        self::assertSame(200, $liveness->handle($this->request('/health/live/details'))->getStatusCode());
        self::assertSame(403, $liveness->handle($this->request('/health/livewire'))->getStatusCode());
        self::assertSame(403, $readiness->handle($this->request('/health/ready'))->getStatusCode());
        self::assertSame(403, (new MetricsHandler(new MetricsRegistry(), $policy))->handle($this->request('/metrics'))->getStatusCode());
    }

    #[Test]
    public function bearerTokenAllowsOnlyConstantTimeEqualCredentials(): void
    {
        $policy = new EndpointAccessPolicy(new EndpointAccessOptions(bearerToken: 'secret-token'));
        $metrics = new MetricsHandler(new MetricsRegistry(), $policy);

        $missing = $metrics->handle($this->request('/metrics'));
        self::assertSame(401, $missing->getStatusCode());
        self::assertSame('Bearer realm="observability"', $missing->getHeaderLine('WWW-Authenticate'));
        self::assertSame('{"error":"unauthorized"}', (string) $missing->getBody());

        foreach (['Bearer wrong', 'Bearer secret-token-extra', 'Bearer', 'Basic secret-token', 'secret-token'] as $header) {
            self::assertSame(401, $metrics->handle($this->request('/metrics', ['Authorization' => $header]))->getStatusCode(), $header);
        }

        self::assertSame(200, $metrics->handle($this->request('/metrics', ['Authorization' => 'Bearer secret-token']))->getStatusCode());
        self::assertSame(200, $metrics->handle($this->request('/metrics', ['Authorization' => 'bearer secret-token']))->getStatusCode());
    }

    #[Test]
    public function basicAuthenticationSupportsPasswordWithColon(): void
    {
        $policy = new EndpointAccessPolicy(new EndpointAccessOptions(
            basicUsername: 'monitor',
            basicPassword: 'p:a:ss',
        ));
        $handler = new ReadinessHandler(new HealthRegistry(), false, false, $policy);
        $valid = 'Basic ' . base64_encode('monitor:p:a:ss');

        self::assertSame(200, $handler->handle($this->request('/health/ready', ['Authorization' => $valid]))->getStatusCode());
        self::assertSame(401, $handler->handle($this->request('/health/ready', ['Authorization' => 'Basic ' . base64_encode('monitor:wrong')]))->getStatusCode());
        self::assertSame(401, $handler->handle($this->request('/health/ready', ['Authorization' => 'Basic !!!']))->getStatusCode());
        $missing = $handler->handle($this->request('/health/ready'));
        self::assertSame(401, $missing->getStatusCode());
        self::assertSame('Basic realm="observability"', $missing->getHeaderLine('WWW-Authenticate'));
    }

    #[Test]
    public function ipAllowlistSupportsIPv4IPv6CidrAndTrustedProxies(): void
    {
        $policy = new EndpointAccessPolicy(new EndpointAccessOptions(
            ipAllowlist: ['203.0.113.0/24', '192.0.2.10', '2001:db8::/32'],
            trustedProxies: ['10.0.0.1'],
        ));
        $handler = new MetricsHandler(new MetricsRegistry(), $policy);

        self::assertSame(200, $handler->handle($this->request('/metrics', [], '203.0.113.7'))->getStatusCode());
        self::assertSame(403, $handler->handle($this->request('/metrics', [], '203.0.114.7'))->getStatusCode());
        self::assertSame(200, $handler->handle($this->request('/metrics', [], '192.0.2.10'))->getStatusCode());
        self::assertSame(200, $handler->handle($this->request('/metrics', [], '2001:db8::1'))->getStatusCode());
        self::assertSame(403, $handler->handle($this->request('/metrics', [], '2001:db9::1'))->getStatusCode());
        self::assertSame(403, $handler->handle($this->request('/metrics', [], 'unknown'))->getStatusCode());

        self::assertSame(200, $handler->handle($this->request('/metrics', ['X-Forwarded-For' => '203.0.113.7'], '10.0.0.1'))->getStatusCode());
        self::assertSame(403, $handler->handle($this->request('/metrics', ['X-Forwarded-For' => '203.0.113.7'], '198.51.100.1'))->getStatusCode());
        self::assertSame(200, $handler->handle($this->request('/metrics', ['X-Forwarded-For' => 'spoof, 203.0.113.7, 10.0.0.1'], '10.0.0.1'))->getStatusCode());
    }

    #[Test]
    public function middlewareOnlyProtectsConfiguredPathsAndDelegatesOthers(): void
    {
        $policy = new EndpointAccessPolicy(new EndpointAccessOptions(protectedPaths: ['/internal/metrics']));
        $middleware = new EndpointAccessMiddleware($policy);

        $metrics = $middleware->process($this->request('/internal/metrics'), new RequestHandlerSpy(new Response(200)));
        self::assertSame(403, $metrics->getStatusCode());

        $other = $middleware->process($this->request('/internal/metrics-public'), new RequestHandlerSpy(new Response(200)));
        self::assertSame(200, $other->getStatusCode());

        $unprotected = $middleware->process($this->request('/metrics'), new RequestHandlerSpy(new Response(200)));
        self::assertSame(200, $unprotected->getStatusCode());
    }

    #[Test]
    public function optionsValidateAndRedactSecrets(): void
    {
        $options = new EndpointAccessOptions(
            bearerToken: 'secret-token',
            basicUsername: 'admin',
            basicPassword: 'secret-password',
            ipAllowlist: ['127.0.0.1/32'],
        );
        $debug = $options->__debugInfo();
        self::assertSame('[redacted]', $debug['bearerToken']);
        self::assertSame('[redacted]', $debug['basicPassword']);
        self::assertSame('admin', $debug['basicUsername']);
        self::assertStringNotContainsString('secret-token', var_export($debug, true));
        self::assertStringNotContainsString('secret-password', var_export($debug, true));

        foreach ([
            static fn () => new EndpointAccessOptions(bearerToken: ''),
            static fn () => new EndpointAccessOptions(basicUsername: 'admin'),
            static fn () => new EndpointAccessOptions(basicPassword: 'secret'),
            static fn () => new EndpointAccessOptions(publicPaths: ['metrics']),
            static fn () => new EndpointAccessOptions(publicPaths: ['/metrics?x=1']),
            static fn () => new EndpointAccessOptions(ipAllowlist: ['not-an-ip']),
            static fn () => new EndpointAccessOptions(ipAllowlist: ['10.0.0.0/33']),
            static fn () => new EndpointAccessOptions(trustedProxies: ['2001:db8::/129']),
        ] as $case) {
            try {
                $case();
                self::fail('Invalid endpoint access options must fail');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function providerDefaultsToFailClosedAndSupportsExplicitConfig(): void
    {
        $app = $this->app();
        self::assertSame(403, $app->get(LivenessHandler::class)->handle($this->request('/health/live'))->getStatusCode());
        self::assertSame(403, $app->get(ReadinessHandler::class)->handle($this->request('/health/ready'))->getStatusCode());
        self::assertSame(403, $app->get(MetricsHandler::class)->handle($this->request('/metrics'))->getStatusCode());
        self::assertSame(403, $app->get(PrometheusHandler::class)->handle($this->request('/metrics'))->getStatusCode());
        self::assertSame(403, $app->get(EndpointAccessMiddleware::class)->process($this->request('/health'), new RequestHandlerSpy(new Response(200)))->getStatusCode());
        self::assertSame(200, $app->get(EndpointAccessMiddleware::class)->process($this->request('/orders'), new RequestHandlerSpy(new Response(200)))->getStatusCode());
        $app->shutdown();

        $tokenApp = $this->app(['observability' => ['endpoints' => ['bearer_token' => 'token-1']]]);
        self::assertSame(401, $tokenApp->get(ReadinessHandler::class)->handle($this->request('/health/ready'))->getStatusCode());
        self::assertSame(200, $tokenApp->get(ReadinessHandler::class)->handle($this->request('/health/ready', ['Authorization' => 'Bearer token-1']))->getStatusCode());
        self::assertSame(200, $tokenApp->get(MetricsHandler::class)->handle($this->request('/metrics', ['Authorization' => 'Bearer token-1']))->getStatusCode());
        $tokenApp->shutdown();

        $livenessPublicApp = $this->app(['observability' => ['endpoints' => ['public_paths' => ['/health/live']]]]);
        self::assertSame(200, $livenessPublicApp->get(LivenessHandler::class)->handle($this->request('/health/live'))->getStatusCode());
        self::assertSame(403, $livenessPublicApp->get(ReadinessHandler::class)->handle($this->request('/health/ready'))->getStatusCode());
        self::assertSame(403, $livenessPublicApp->get(MetricsHandler::class)->handle($this->request('/metrics'))->getStatusCode());
        $livenessPublicApp->shutdown();

        $ipApp = $this->app(['observability' => ['endpoints' => ['ip_allowlist' => ['127.0.0.1']]]]);
        self::assertSame(200, $ipApp->get(MetricsHandler::class)->handle($this->request('/metrics', [], '127.0.0.1'))->getStatusCode());
        self::assertSame(403, $ipApp->get(MetricsHandler::class)->handle($this->request('/metrics', [], '127.0.0.2'))->getStatusCode());
        $ipApp->shutdown();

        $publicApp = $this->app(['observability' => ['endpoints' => ['public' => true]]]);
        self::assertSame(200, $publicApp->get(LivenessHandler::class)->handle($this->request('/health/live'))->getStatusCode());
        self::assertSame(200, $publicApp->get(MetricsHandler::class)->handle($this->request('/metrics'))->getStatusCode());
        $publicApp->shutdown();
    }

    #[Test]
    public function providerRejectsInvalidEndpointAccessConfig(): void
    {
        foreach ([
            ['observability' => ['endpoints' => 'invalid']],
            ['observability' => ['endpoints' => ['public' => 'yes']]],
            ['observability' => ['endpoints' => ['public_paths' => '/health']]],
            ['observability' => ['endpoints' => ['bearer_token' => '']]],
            ['observability' => ['endpoints' => ['basic_username' => 'admin']]],
            ['observability' => ['endpoints' => ['ip_allowlist' => ['not-an-ip']]]],
        ] as $config) {
            $app = new Application($this->tempDirectory(), new Config($config), new Env());
            $app->register(new ObservabilityServiceProvider());

            try {
                $app->boot();
                $app->get(ReadinessHandler::class);
                self::fail('Expected ObservabilityException');
            } catch (ObservabilityException) {
                self::addToAssertionCount(1);
            } finally {
                if (!$app->isShutdown()) {
                    try {
                        $app->shutdown();
                    } catch (\Throwable) {
                    }
                }
            }
        }
    }
}
