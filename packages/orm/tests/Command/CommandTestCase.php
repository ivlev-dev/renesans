<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests\Command;

require_once __DIR__ . '/../TestCase.php';

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Console\CommandInterface;
use Renesans\Console\Console;
use Renesans\Console\Output;
use Renesans\Database\ConnectionInterface;
use Renesans\Bindings\Orm\OrmServiceProvider;
use Renesans\Orm\Tests\Fixtures\User;
use Renesans\Orm\Tests\TestCase;
use Throwable;

abstract class CommandTestCase extends TestCase
{
    /** @var list<string> */
    private array $tempDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirectories as $directory) {
            $this->removeDirectory($directory);
        }

        $this->tempDirectories = [];
        parent::tearDown();
    }

    protected function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-orm-command-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->tempDirectories[] = $path;

        return $path;
    }

    protected function makeApp(mixed $classes = null): Application
    {
        $path = $this->tempDatabasePath();
        $values = [
            'database' => [
                'default' => 'sqlite',
                'connections' => [
                    'sqlite' => [
                        'driver' => 'sqlite',
                        'database' => $path,
                        'pool' => ['max_connections' => 2],
                    ],
                ],
            ],
        ];

        if ($classes !== null) {
            $values['orm'] = ['classes' => $classes];
        }

        $app = new Application($this->tempDirectory(), new Config($values), new Env());
        $app->register(new OrmServiceProvider())->boot();

        return $app;
    }

    /**
     * @param list<CommandInterface> $commands
     * @param list<string> $tokens
     * @return array{code: int, stdout: string, stderr: string}
     */
    protected function runConsole(Application $app, array $commands, array $tokens): array
    {
        $console = new Console();

        foreach ($commands as $command) {
            $console->add($command);
        }

        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');

        if (!is_resource($stdout) || !is_resource($stderr)) {
            $this->fail('Unable to open memory streams');
        }

        try {
            $code = $console->run($tokens, new Output($stdout, $stderr));

            return [
                'code' => $code,
                'stdout' => $this->streamContents($stdout),
                'stderr' => $this->streamContents($stderr),
            ];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }

        return ['code' => 1, 'stdout' => '', 'stderr' => ''];
    }

    /**
     * @return list<string>
     */
    protected function tableNames(Application $app): array
    {
        $connection = $app->get(ConnectionInterface::class);

        if (!$connection instanceof ConnectionInterface) {
            $this->fail('Default connection is invalid');
        }

        $names = $connection->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
        )->column();

        return array_values(array_map(static fn (mixed $name): string => (string) $name, $names));
    }

    protected function shutdown(Application $app): void
    {
        if ($app->isShutdown()) {
            return;
        }

        try {
            $app->shutdown();
        } catch (Throwable) {
        }
    }

    /**
     * @param resource $stream
     */
    protected function streamContents(mixed $stream): string
    {
        if (!is_resource($stream)) {
            return '';
        }

        rewind($stream);
        $contents = stream_get_contents($stream);

        return is_string($contents) ? $contents : '';
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $full = $path . '/' . $entry;

            if (is_dir($full) && !is_link($full)) {
                $this->removeDirectory($full);
            } else {
                @unlink($full);
            }
        }

        @rmdir($path);
    }
}
