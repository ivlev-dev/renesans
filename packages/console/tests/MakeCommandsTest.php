<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Bindings\Console\Command\MakeCommandCommand;
use Renesans\Bindings\Console\Command\MakeControllerCommand;
use Renesans\Bindings\Console\Command\MakeMiddlewareCommand;
use Renesans\Bindings\Console\Command\MakeProviderCommand;
use Renesans\Bindings\Console\Command\MakeRequestCommand;
use Renesans\Bindings\Console\Command\MakeTestCommand;
use Renesans\Console\CommandInterface;
use Renesans\Console\Console;
use Renesans\Console\Output;
use Renesans\EventLoop\Loop;

final class MakeCommandsTest extends TestCase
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
     * @param list<string> $argv
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runCommand(CommandInterface $command, array $argv): array
    {
        $console = new Console();
        $console->add($command);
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

    /**
     * @param array<string, mixed> $values
     */
    private function makeApp(array $values = []): Application
    {
        return new Application($this->makeTempDirectory(), new Config($values), new Env());
    }

    #[Test]
    public function itGeneratesAllScaffoldTypesInConfiguredLocations(): void
    {
        $directory = $this->makeTempDirectory();
        $app = new Application($directory, new Config([
            'console' => [
                'generators' => [
                    'test' => ['path' => 'tests', 'namespace' => 'Demo\\Tests'],
                ],
            ],
        ]), new Env());

        $controller = $this->runCommand(
            new MakeControllerCommand($app),
            ['bin/console', 'make:controller', 'UserController'],
        );
        self::assertSame(0, $controller['code']);
        $controllerFile = $directory . '/src/Controller/UserController.php';
        self::assertSame($controllerFile . PHP_EOL, $controller['stdout']);
        self::assertSame('', $controller['stderr']);
        $controllerCode = (string) file_get_contents($controllerFile);
        self::assertStringContainsString('namespace App\\Controller;', $controllerCode);
        self::assertStringContainsString('final class UserController', $controllerCode);
        self::assertStringContainsString('use Psr\\Http\\Message\\ServerRequestInterface;', $controllerCode);
        self::assertStringContainsString('use Renesans\\Http\\Message\\Response;', $controllerCode);

        $middleware = $this->runCommand(
            new MakeMiddlewareCommand($app),
            ['bin/console', 'make:middleware', 'AuditMiddleware'],
        );
        self::assertSame(0, $middleware['code']);
        $middlewareFile = $directory . '/src/Http/Middleware/AuditMiddleware.php';
        self::assertFileExists($middlewareFile);
        $middlewareCode = (string) file_get_contents($middlewareFile);
        self::assertStringContainsString('namespace App\\Http\\Middleware;', $middlewareCode);
        self::assertStringContainsString('implements MiddlewareInterface', $middlewareCode);

        $provider = $this->runCommand(
            new MakeProviderCommand($app),
            ['bin/console', 'make:provider', 'BillingServiceProvider'],
        );
        self::assertSame(0, $provider['code']);
        $providerFile = $directory . '/src/Provider/BillingServiceProvider.php';
        self::assertFileExists($providerFile);
        $providerCode = (string) file_get_contents($providerFile);
        self::assertStringContainsString('namespace App\\Provider;', $providerCode);
        self::assertStringContainsString('implements ServiceProviderInterface', $providerCode);
        self::assertStringContainsString('public function register(Application $app): void', $providerCode);

        $test = $this->runCommand(
            new MakeTestCommand($app),
            ['bin/console', 'make:test', 'UserControllerTest'],
        );
        self::assertSame(0, $test['code']);
        $testFile = $directory . '/tests/UserControllerTest.php';
        self::assertFileExists($testFile);
        $testCode = (string) file_get_contents($testFile);
        self::assertStringContainsString('namespace Demo\\Tests;', $testCode);
        self::assertStringContainsString('final class UserControllerTest extends TestCase', $testCode);
        self::assertStringContainsString('#[Test]', $testCode);

        $request = $this->runCommand(
            new MakeRequestCommand($app),
            ['bin/console', 'make:request', 'UpdateUserRequest'],
        );
        self::assertSame(0, $request['code']);
        $requestFile = $directory . '/src/Http/Request/UpdateUserRequest.php';
        self::assertFileExists($requestFile);
        $requestCode = (string) file_get_contents($requestFile);
        self::assertStringContainsString('namespace App\\Http\\Request;', $requestCode);
        self::assertStringContainsString('final class UpdateUserRequest', $requestCode);
        self::assertStringContainsString('use Psr\\Http\\Message\\ServerRequestInterface;', $requestCode);

        $command = $this->runCommand(
            new MakeCommandCommand($app),
            ['bin/console', 'make:command', 'SyncUsersCommand'],
        );
        self::assertSame(0, $command['code']);
        $commandFile = $directory . '/src/Command/SyncUsersCommand.php';
        self::assertFileExists($commandFile);
        $commandCode = (string) file_get_contents($commandFile);
        self::assertStringContainsString('namespace App\\Command;', $commandCode);
        self::assertStringContainsString('final class SyncUsersCommand extends AbstractCommand', $commandCode);
        self::assertStringContainsString("return 'sync:users';", $commandCode);
    }

    #[Test]
    public function itSupportsNestedNamespacesAndOverrides(): void
    {
        $directory = $this->makeTempDirectory();
        $app = new Application($directory, new Config(), new Env());

        $result = $this->runCommand(
            new MakeControllerCommand($app),
            [
                'bin/console',
                'make:controller',
                'Admin/UserController',
                '--path=app/Http/Controllers',
                '--namespace=Custom\\Http',
            ],
        );

        self::assertSame(0, $result['code']);
        $file = $directory . '/app/Http/Controllers/Admin/UserController.php';
        self::assertFileExists($file);
        self::assertSame($file . PHP_EOL, $result['stdout']);
        $code = (string) file_get_contents($file);
        self::assertStringContainsString('namespace Custom\\Http\\Admin;', $code);
        self::assertStringContainsString('final class UserController', $code);

        $fullName = $this->runCommand(
            new MakeProviderCommand($app),
            ['bin/console', 'make:provider', 'Custom\\Http\\Admin\\AuditProvider', '--namespace=Custom\\Http'],
        );
        self::assertSame(0, $fullName['code']);
        self::assertFileExists($directory . '/src/Provider/Admin/AuditProvider.php');
    }

    #[Test]
    public function itRefusesToOverwriteWithoutForceAndSupportsDryRun(): void
    {
        $app = $this->makeApp();
        $command = new MakeControllerCommand($app);

        $first = $this->runCommand($command, ['bin/console', 'make:controller', 'OrderController']);
        self::assertSame(0, $first['code']);
        $file = trim($first['stdout']);
        file_put_contents($file, 'existing');

        $dryRun = $this->runCommand($command, ['bin/console', 'make:controller', 'OrderController', '--dry-run']);
        self::assertSame(0, $dryRun['code']);
        self::assertStringContainsString('Would overwrite', $dryRun['stdout']);
        self::assertSame('existing', (string) file_get_contents($file));

        $dryCreate = $this->runCommand($command, ['bin/console', 'make:controller', 'InvoiceController', '--dry-run']);
        self::assertSame(0, $dryCreate['code']);
        self::assertStringContainsString('Would create', $dryCreate['stdout']);
        self::assertFileDoesNotExist($app->basePath('src/Controller/InvoiceController.php'));

        $refused = $this->runCommand($command, ['bin/console', 'make:controller', 'OrderController']);
        self::assertSame(1, $refused['code']);
        self::assertStringContainsString('already exists', $refused['stderr']);
        self::assertSame('existing', (string) file_get_contents($file));

        $forced = $this->runCommand($command, ['bin/console', 'make:controller', 'OrderController', '--force']);
        self::assertSame(0, $forced['code']);
        $forcedCode = (string) file_get_contents($file);
        self::assertStringContainsString('final class OrderController', $forcedCode);
    }

    #[Test]
    public function itRejectsInvalidClassNamesAndEmptyNamespace(): void
    {
        $app = $this->makeApp();

        $invalid = $this->runCommand(
            new MakeControllerCommand($app),
            ['bin/console', 'make:controller', '123Invalid'],
        );
        self::assertSame(1, $invalid['code']);
        self::assertStringContainsString('Invalid class name', $invalid['stderr']);

        $emptyNamespace = $this->runCommand(
            new MakeControllerCommand($app),
            ['bin/console', 'make:controller', 'ValidController', '--namespace='],
        );
        self::assertSame(1, $emptyNamespace['code']);
        self::assertStringContainsString('namespace', $emptyNamespace['stderr']);

        $invalidPath = $this->runCommand(
            new MakeControllerCommand($app),
            ['bin/console', 'make:controller', 'ValidController', '--path='],
        );
        self::assertSame(1, $invalidPath['code']);
        self::assertStringContainsString('path', $invalidPath['stderr']);
    }
}
