<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use App\Command\ConfigCacheCommand;
use App\Command\ConfigClearCommand;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\ConfigCache;
use Renesans\Config\Env;
use Renesans\Console\Console;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Console\Output;
use Renesans\EventLoop\Loop;
use RuntimeException;
use Throwable;

final class ConsoleCommandsTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $tempPaths = [];

    protected function setUp(): void
    {
        Loop::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();

        foreach ($this->tempPaths as $path) {
            $this->removePath($path);
        }

        $this->tempPaths = [];
    }

    private function makeApp(): Application
    {
        $app = require dirname(__DIR__) . '/bootstrap.php';

        if (!$app instanceof Application) {
            throw new RuntimeException('bootstrap.php must return an Application instance');
        }

        return $app;
    }

    private function makeTempDir(): string
    {
        $path = sys_get_temp_dir() . '/renesans-console-cmd-test-' . bin2hex(random_bytes(8));

        if (!mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException('Failed to create temp directory');
        }

        $this->tempPaths[] = $path;

        return $path;
    }

    private function removePath(string $path): void
    {
        if (is_dir($path)) {
            $entries = scandir($path);

            if ($entries !== false) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }

                    $this->removePath($path . '/' . $entry);
                }
            }

            @rmdir($path);

            return;
        }

        if (file_exists($path)) {
            @unlink($path);
        }
    }

    /**
     * @param list<string> $argv
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runConsole(Console $console, array $argv): array
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $code = $console->run($argv, new Output($stdout, $stderr));
            rewind($stdout);
            rewind($stderr);

            return [
                'code' => $code,
                'stdout' => (string) stream_get_contents($stdout),
                'stderr' => (string) stream_get_contents($stderr),
            ];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    /**
     * @param list<string> $argv
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runKernel(array $argv): array
    {
        $app = $this->makeApp();
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $kernel = new ConsoleKernel($app);
            $code = $kernel->run($argv, new Output($stdout, $stderr));
            rewind($stdout);
            rewind($stderr);

            return [
                'code' => $code,
                'stdout' => (string) stream_get_contents($stdout),
                'stderr' => (string) stream_get_contents($stderr),
            ];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    #[Test]
    public function itRegistersConsoleDxCommandsInSkeleton(): void
    {
        $result = $this->runKernel(['bin/console', 'list']);

        self::assertSame(0, $result['code']);
        self::assertSame('', $result['stderr']);

        foreach ([
            'about',
            'route:list',
            'config:cache',
            'config:clear',
            'make:controller',
            'make:provider',
            'make:middleware',
            'make:test',
            'make:request',
            'make:command',
        ] as $command) {
            self::assertStringContainsString($command, $result['stdout']);
        }
    }

    #[Test]
    public function itListsSkeletonRoutesWithFilters(): void
    {
        $all = $this->runKernel(['bin/console', 'route:list']);

        self::assertSame(0, $all['code']);
        self::assertSame('', $all['stderr']);
        self::assertStringContainsString('/health', $all['stdout']);
        self::assertStringContainsString('/api/me', $all['stdout']);
        self::assertStringContainsString('/auth/login', $all['stdout']);
        self::assertStringContainsString('Closure (', $all['stdout']);

        $filtered = $this->runKernel([
            'bin/console',
            'route:list',
            '--method=POST',
            '--path=/auth/login',
        ]);
        self::assertSame(0, $filtered['code']);
        self::assertStringContainsString('1 route(s)', $filtered['stdout']);
        self::assertStringContainsString('/auth/login', $filtered['stdout']);
        self::assertStringNotContainsString('/health', $filtered['stdout']);
    }

    #[Test]
    public function itShowsAboutWithoutSecrets(): void
    {
        $result = $this->runKernel(['bin/console', 'about']);

        self::assertSame(0, $result['code']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString(PHP_VERSION, $result['stdout']);
        self::assertStringContainsString('App\\Provider\\AppServiceProvider', $result['stdout']);
        self::assertStringContainsString('renesans/console', $result['stdout']);
        self::assertStringContainsString('json', $result['stdout']);
        self::assertStringNotContainsString('mail.smtp.password', $result['stdout']);
        self::assertStringNotContainsString('MAIL_PASSWORD', $result['stdout']);
    }

    #[Test]
    public function itCachesFreshConfigurationAndClearsIt(): void
    {
        $directory = $this->makeTempDir();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        file_put_contents(
            $configDirectory . '/app.php',
            "<?php\nreturn ['name' => 'Cached Skeleton', 'value' => \$env?->get('CACHE_VALUE', 'missing')];\n",
        );
        $env = new Env(['CACHE_VALUE' => 'from-env']);
        $app = new Application($directory, Config::fromDirectory($configDirectory, $env), $env);
        $console = new Console();
        $console->add(new ConfigCacheCommand($app));
        $console->add(new ConfigClearCommand($app));
        $cachePath = $directory . '/storage/cache/config.json';

        try {
            $cached = $this->runConsole($console, ['bin/console', 'config:cache']);
            self::assertSame(0, $cached['code']);
            self::assertSame('', $cached['stderr']);
            self::assertStringContainsString($cachePath, $cached['stdout']);
            self::assertFileExists($cachePath);
            self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory, null, $env));
            self::assertNotNull(ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $env));

            $loaded = ConfigCache::load($cachePath);
            self::assertSame('Cached Skeleton', $loaded->get('app.name'));
            self::assertSame('from-env', $loaded->get('app.value'));

            $cleared = $this->runConsole($console, ['bin/console', 'config:clear']);
            self::assertSame(0, $cleared['code']);
            self::assertStringContainsString('cleared', $cleared['stdout']);
            self::assertFileDoesNotExist($cachePath);

            $clearedAgain = $this->runConsole($console, ['bin/console', 'config:clear']);
            self::assertSame(0, $clearedAgain['code']);
            self::assertStringContainsString('No configuration cache found', $clearedAgain['stdout']);

            $custom = $this->runConsole($console, ['bin/console', 'config:cache', '--path=custom/config.json']);
            self::assertSame(0, $custom['code']);
            self::assertFileExists($directory . '/custom/config.json');
        } finally {
            $app->shutdown();
        }
    }

    #[Test]
    public function itRejectsClosuresWhenCachingConfiguration(): void
    {
        $directory = $this->makeTempDir();
        $app = new Application($directory, new Config([
            'app' => [
                'factory' => static fn (): string => 'not serializable',
            ],
        ]), new Env());
        $console = new Console();
        $console->add(new ConfigCacheCommand($app));

        try {
            $result = $this->runConsole($console, ['bin/console', 'config:cache']);

            self::assertSame(1, $result['code']);
            self::assertStringContainsString('Closure', $result['stderr']);
            self::assertStringContainsString('app.factory', $result['stderr']);
            self::assertFileDoesNotExist($directory . '/storage/cache/config.json');
        } catch (Throwable $error) {
            self::fail($error->getMessage());
        } finally {
            $app->shutdown();
        }
    }
}
