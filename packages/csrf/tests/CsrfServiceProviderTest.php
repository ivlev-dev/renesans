<?php

declare(strict_types=1);

namespace Renesans\Csrf\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Csrf\CsrfException;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Csrf\CsrfOptions;
use Renesans\Bindings\Csrf\CsrfServiceProvider;
use Renesans\Csrf\CsrfTokenManager;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use stdClass;
use Throwable;

final class CsrfServiceProviderTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @rmdir($path);
        }

        $this->paths = [];
        parent::tearDown();
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-csrf-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config): Application
    {
        return new Application($this->tempDirectory(), new Config($config), new Env());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function bootedApp(array $config): Application
    {
        $app = $this->app($config);
        $app->register(new CsrfServiceProvider());
        $app->boot();

        return $app;
    }

    private static function innerHandler(?ResponseInterface $response = null): RequestHandlerInterface
    {
        $response ??= new Response(200, [], 'ok');

        return new class ($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }

    #[Test]
    public function itRegistersDefaultServicesFromEmptyConfig(): void
    {
        $app = $this->bootedApp([]);
        $options = $app->get(CsrfOptions::class);
        $manager = $app->get(CsrfTokenManager::class);
        $middleware = $app->get(CsrfMiddleware::class);

        self::assertEquals(CsrfOptions::default(), $options);
        self::assertSame($options, $app->get(CsrfOptions::class));
        self::assertInstanceOf(CsrfTokenManager::class, $manager);
        self::assertSame($manager, $app->get(CsrfTokenManager::class));
        self::assertInstanceOf(CsrfMiddleware::class, $middleware);
        self::assertSame($middleware, $app->get(CsrfMiddleware::class));
        self::assertSame($options, $middleware->getOptions());

        $response = $middleware->process(new ServerRequest('POST', '/submit'), self::innerHandler());
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('Invalid CSRF token', (string) $response->getBody());

        $app->shutdown();
    }

    #[Test]
    public function itBuildsOptionsAndMiddlewareFromConfig(): void
    {
        $skipWhen = static fn (ServerRequestInterface $request): bool => $request->getAttribute('skip') === true;
        $reasons = [];
        $failureHandler = static function (ServerRequestInterface $request, ?string $providedToken, string $reason) use (&$reasons): ResponseInterface {
            $reasons[] = [$providedToken, $reason];

            return new Response(418, ['Content-Type' => 'text/plain'], 'custom:' . $reason);
        };

        $app = $this->bootedApp([
            'csrf' => [
                'header_name' => 'X-XSRF-TOKEN',
                'field_name' => 'csrf',
                'protected_methods' => ['POST', 'PATCH'],
                'except_paths' => ['/webhook', '/api/*'],
                'skip_when' => $skipWhen,
                'accept_json_token' => true,
                'failure_status_code' => 422,
                'failure_message' => 'Bad CSRF token',
                'failure_handler' => $failureHandler,
            ],
        ]);

        $options = $app->get(CsrfOptions::class);
        self::assertInstanceOf(CsrfOptions::class, $options);
        self::assertSame('X-XSRF-TOKEN', $options->headerName);
        self::assertSame('csrf', $options->fieldName);
        self::assertSame(['POST', 'PATCH'], $options->protectedMethods);
        self::assertSame(['/webhook', '/api/*'], $options->exceptPaths);
        self::assertSame($skipWhen, $options->skipWhen);
        self::assertTrue($options->acceptJsonToken);
        self::assertSame(422, $options->failureStatusCode);
        self::assertSame('Bad CSRF token', $options->failureMessage);

        $middleware = $app->get(CsrfMiddleware::class);
        self::assertSame($options, $middleware->getOptions());

        $failed = $middleware->process(new ServerRequest('POST', '/submit'), self::innerHandler());
        self::assertSame(418, $failed->getStatusCode());
        self::assertSame('custom:missing_session', (string) $failed->getBody());
        self::assertSame([[null, 'missing_session']], $reasons);

        $skippedByAttribute = $middleware->process(
            (new ServerRequest('POST', '/submit'))->withAttribute('skip', true),
            self::innerHandler(),
        );
        self::assertSame(200, $skippedByAttribute->getStatusCode());

        $skippedByPath = $middleware->process(new ServerRequest('POST', '/webhook'), self::innerHandler());
        self::assertSame(200, $skippedByPath->getStatusCode());

        $app->shutdown();
    }

    #[Test]
    public function itResolvesCallableServicesForSkipWhenAndFailureHandler(): void
    {
        $handlerService = new class () {
            public function __invoke(ServerRequestInterface $request, ?string $providedToken, string $reason): ResponseInterface
            {
                return new Response(451, ['Content-Type' => 'text/plain'], 'service:' . $reason);
            }
        };
        $skipFalse = new class () {
            public function __invoke(ServerRequestInterface $request): bool
            {
                return false;
            }
        };
        $skipTrue = new class () {
            public function __invoke(ServerRequestInterface $request): bool
            {
                return true;
            }
        };

        $app = $this->app([
            'csrf' => [
                'skip_when' => 'csrf.skip.false',
                'failure_handler' => 'csrf.failure.handler',
            ],
        ]);
        $container = $app->getContainer();
        $container->value('csrf.skip.false', $skipFalse);
        $container->value('csrf.skip.true', $skipTrue);
        $container->value('csrf.failure.handler', $handlerService);
        $app->register(new CsrfServiceProvider());
        $app->boot();

        $middleware = $app->get(CsrfMiddleware::class);
        $response = $middleware->process(new ServerRequest('POST', '/submit'), self::innerHandler());
        self::assertSame(451, $response->getStatusCode());
        self::assertSame('service:missing_session', (string) $response->getBody());
        $app->shutdown();

        $skippingApp = $this->app([
            'csrf' => [
                'skip_when' => 'csrf.skip.true',
            ],
        ]);
        $skippingApp->getContainer()->value('csrf.skip.true', $skipTrue);
        $skippingApp->register(new CsrfServiceProvider());
        $skippingApp->boot();
        $skipped = $skippingApp->get(CsrfMiddleware::class)->process(new ServerRequest('POST', '/submit'), self::innerHandler());
        self::assertSame(200, $skipped->getStatusCode());
        $skippingApp->shutdown();
    }

    #[Test]
    public function itUsesExplicitConfigObjectsAndRespectsContainerOverrides(): void
    {
        $options = new CsrfOptions(headerName: 'X-Cfg', failureMessage: 'Config failure');
        $manager = new CsrfTokenManager();
        $middleware = new CsrfMiddleware($options);

        $app = $this->bootedApp([
            'csrf' => [
                'options' => $options,
                'manager' => $manager,
                'middleware' => $middleware,
            ],
        ]);
        self::assertSame($options, $app->get(CsrfOptions::class));
        self::assertSame($manager, $app->get(CsrfTokenManager::class));
        self::assertSame($middleware, $app->get(CsrfMiddleware::class));
        $app->shutdown();

        $overrideApp = $this->app(['csrf' => ['options' => 'invalid-but-ignored']]);
        $container = $overrideApp->getContainer();
        $overrideOptions = new CsrfOptions(headerName: 'X-Di');
        $overrideManager = new CsrfTokenManager();
        $overrideMiddleware = new CsrfMiddleware($overrideOptions);
        $container->value(CsrfOptions::class, $overrideOptions);
        $container->value(CsrfTokenManager::class, $overrideManager);
        $container->value(CsrfMiddleware::class, $overrideMiddleware);
        $overrideApp->register(new CsrfServiceProvider());
        $overrideApp->boot();

        self::assertSame($overrideOptions, $overrideApp->get(CsrfOptions::class));
        self::assertSame($overrideManager, $overrideApp->get(CsrfTokenManager::class));
        self::assertSame($overrideMiddleware, $overrideApp->get(CsrfMiddleware::class));
        $overrideApp->shutdown();
    }

    #[Test]
    public function itIsLazyForMiddlewareServicesDuringBoot(): void
    {
        $app = $this->app([
            'csrf' => [
                'failure_handler' => 'missing.handler',
            ],
        ]);
        $app->register(new CsrfServiceProvider());
        $app->boot();

        try {
            $app->get(CsrfMiddleware::class);
            self::fail('Expected CsrfException for missing failure handler service');
        } catch (CsrfException $exception) {
            self::assertStringContainsString('missing.handler', $exception->getMessage());
        }
    }

    #[Test]
    public function itRejectsInvalidConfiguration(): void
    {
        $invalidConfigs = [
            ['csrf' => 'invalid'],
            ['csrf' => ['options' => 'bad']],
            ['csrf' => ['manager' => 'bad']],
            ['csrf' => ['middleware' => 'bad']],
            ['csrf' => ['protected_methods' => 'POST']],
            ['csrf' => ['protected_methods' => [123]]],
            ['csrf' => ['protected_methods' => ['post']]],
            ['csrf' => ['protected_methods' => ['POST', 'POST']]],
            ['csrf' => ['protected_methods' => []]],
            ['csrf' => ['except_paths' => 'not-array']],
            ['csrf' => ['except_paths' => [123]]],
            ['csrf' => ['except_paths' => ['relative']]],
            ['csrf' => ['header_name' => 'Bad Header']],
            ['csrf' => ['header_name' => '']],
            ['csrf' => ['field_name' => '']],
            ['csrf' => ['field_name' => 123]],
            ['csrf' => ['skip_when' => 123]],
            ['csrf' => ['skip_when' => 'missing.service']],
            ['csrf' => ['accept_json_token' => 'yes']],
            ['csrf' => ['failure_status_code' => 'abc']],
            ['csrf' => ['failure_status_code' => 200]],
            ['csrf' => ['failure_message' => 123]],
            ['csrf' => ['failure_message' => '']],
            ['csrf' => ['failure_handler' => 123]],
            ['csrf' => ['failure_handler' => 'missing.handler']],
            ['csrf' => ['failure_handler' => 'csrf.bad.handler']],
        ];

        foreach ($invalidConfigs as $index => $config) {
            $app = $this->app($config);

            if ($config === ['csrf' => ['failure_handler' => 'csrf.bad.handler']]) {
                $app->getContainer()->value('csrf.bad.handler', new stdClass());
            }

            $app->register(new CsrfServiceProvider());

            try {
                $app->boot();
                $app->get(CsrfMiddleware::class);
                self::fail('Expected CsrfException for invalid configuration #' . $index);
            } catch (CsrfException) {
                self::addToAssertionCount(1);
            } finally {
                if (!$app->isShutdown()) {
                    try {
                        $app->shutdown();
                    } catch (Throwable) {
                    }
                }
            }
        }
    }
}
