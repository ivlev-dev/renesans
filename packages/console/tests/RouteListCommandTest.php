<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Bindings\Console\Command\RouteListCommand;
use Renesans\Console\Console;
use Renesans\Console\Output;
use Renesans\EventLoop\Loop;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;

final class RouteListCommandTest extends TestCase
{
    protected function setUp(): void
    {
        Loop::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();
        parent::tearDown();
    }

    /**
     * @param list<list<string>> $tokens
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runRouteList(Application $app, array $argv): array
    {
        $console = new Console();
        $console->add(new RouteListCommand($app));
        $streams = $this->makeStreams();

        try {
            $code = $console->run($argv, new Output($streams['stdout'], $streams['stderr']));

            return [
                'code' => $code,
                'stdout' => $this->streamContents($streams['stdout']),
                'stderr' => $this->streamContents($streams['stderr']),
            ];
        } finally {
            $this->closeStreams($streams);
        }
    }

    private function makeAppWithRouter(Router $router): Application
    {
        $directory = $this->makeTempDirectory();
        $app = new Application($directory, new Config([
            'http' => ['handler' => Router::class],
        ]), new Env());
        $app->getContainer()->value(Router::class, $router);

        return $app;
    }

    #[Test]
    public function itListsRoutesFromRouter(): void
    {
        $router = new Router();
        $router->get('/health', static fn (): ResponseInterface => new Response(200));
        $router->post('/users/{id}', new DemoRequestHandler());
        $router->delete('/users/{id}', [new DemoRequestHandler(), 'handle']);
        $app = $this->makeAppWithRouter($router);

        $result = $this->runRouteList($app, ['bin/console', 'route:list']);

        self::assertSame(0, $result['code']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString('3 route(s)', $result['stdout']);
        self::assertStringContainsString('GET', $result['stdout']);
        self::assertStringContainsString('/health', $result['stdout']);
        self::assertStringContainsString('POST', $result['stdout']);
        self::assertStringContainsString('/users/{id}', $result['stdout']);
        self::assertStringContainsString(DemoRequestHandler::class, $result['stdout']);
        self::assertStringContainsString(DemoRequestHandler::class . '::handle', $result['stdout']);
        self::assertStringContainsString('Closure (', $result['stdout']);
        self::assertStringNotContainsString('Name', $result['stdout']);
    }

    #[Test]
    public function itFiltersRoutesByMethodPathAndName(): void
    {
        $router = new Router();
        $router->get('/health', static fn (): ResponseInterface => new Response(200));
        $router->post('/users/{id}', new DemoRequestHandler());
        $router->get('/users', new DemoRequestHandler());
        $app = $this->makeAppWithRouter($router);

        $byMethod = $this->runRouteList($app, ['bin/console', 'route:list', '--method=post']);
        self::assertSame(0, $byMethod['code']);
        self::assertStringContainsString('1 route(s)', $byMethod['stdout']);
        self::assertStringContainsString('/users/{id}', $byMethod['stdout']);
        self::assertStringNotContainsString('/health', $byMethod['stdout']);

        $byPath = $this->runRouteList($app, ['bin/console', 'route:list', '--path=/users']);
        self::assertSame(0, $byPath['code']);
        self::assertStringContainsString('2 route(s)', $byPath['stdout']);
        self::assertStringNotContainsString('/health', $byPath['stdout']);

        $byName = $this->runRouteList($app, ['bin/console', 'route:list', '--name=DemoRequestHandler']);
        self::assertSame(0, $byName['code']);
        self::assertStringContainsString('2 route(s)', $byName['stdout']);
        self::assertStringNotContainsString('/health', $byName['stdout']);

        $noMatch = $this->runRouteList($app, ['bin/console', 'route:list', '--path=/missing']);
        self::assertSame(0, $noMatch['code']);
        self::assertStringContainsString('No routes matched', $noMatch['stdout']);
    }

    #[Test]
    public function itSupportsRoutersWithNamesAndReportsMissingRouter(): void
    {
        $directory = $this->makeTempDirectory();
        $app = new Application($directory, new Config([
            'http' => ['handler' => NamedDemoRouter::class],
        ]), new Env());
        $app->getContainer()->value(NamedDemoRouter::class, new NamedDemoRouter());

        $named = $this->runRouteList($app, ['bin/console', 'route:list', '--name=home']);
        self::assertSame(0, $named['code']);
        self::assertStringContainsString('1 route(s)', $named['stdout']);
        self::assertStringContainsString('home', $named['stdout']);
        self::assertStringContainsString('/home', $named['stdout']);

        $noRouterApp = new Application(
            $this->makeTempDirectory(),
            new Config(['http' => ['handler' => 'missing.handler']]),
            new Env(),
        );
        $noRouter = $this->runRouteList($noRouterApp, ['bin/console', 'route:list']);
        self::assertSame(0, $noRouter['code']);
        self::assertStringContainsString('No HTTP router is configured.', $noRouter['stdout']);
    }

    #[Test]
    public function itRejectsEmptyFilterValue(): void
    {
        $app = $this->makeAppWithRouter(new Router());

        $result = $this->runRouteList($app, ['bin/console', 'route:list', '--method=']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('--method', $result['stderr']);
    }
}

final class DemoRequestHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200);
    }
}

final class NamedDemoRouter
{
    /**
     * @return list<array{method: string, path: string, name: string, handler: callable}>
     */
    public function routes(): array
    {
        return [
            [
                'method' => 'GET',
                'path' => '/home',
                'name' => 'home',
                'handler' => static fn (): ResponseInterface => new Response(200),
            ],
        ];
    }
}
