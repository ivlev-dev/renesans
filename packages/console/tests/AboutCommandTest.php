<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Bindings\Console\Command\AboutCommand;
use Renesans\Console\Console;
use Renesans\Console\Output;
use Renesans\Console\Tests\Fixtures\TestCommandProvider;
use Renesans\EventLoop\Loop;

final class AboutCommandTest extends TestCase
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

    #[Test]
    public function itDisplaysEnvironmentRuntimePackagesProvidersAndSafeConfig(): void
    {
        $directory = $this->makeTempDirectory();
        $config = new Config([
            'app' => [
                'name' => 'About Demo',
                'env' => 'testing',
                'debug' => true,
                'url' => 'http://localhost:8080',
            ],
            'http' => ['address' => '127.0.0.1:8080'],
            'mail' => [
                'mailer' => 'log',
                'smtp' => [
                    'host' => 'smtp.example.com',
                    'password' => 'super-secret-password',
                ],
            ],
            'logging' => ['channel' => 'app', 'level' => 'debug'],
            'database' => ['default' => 'sqlite'],
        ]);
        $app = new Application($directory, $config, new Env());
        $app->register(new TestCommandProvider());
        $app->boot();
        $console = new Console();
        $console->add(new AboutCommand($app));
        $streams = $this->makeStreams();

        try {
            $code = $console->run(['bin/console', 'about'], new Output($streams['stdout'], $streams['stderr']));
            $stdout = $this->streamContents($streams['stdout']);
            $stderr = $this->streamContents($streams['stderr']);

            self::assertSame(0, $code);
            self::assertSame('', $stderr);
            self::assertStringContainsString(PHP_VERSION, $stdout);
            self::assertStringContainsString(PHP_SAPI, $stdout);
            self::assertStringContainsString('About Demo', $stdout);
            self::assertStringContainsString('testing', $stdout);
            self::assertStringContainsString('json', $stdout);
            self::assertStringContainsString(TestCommandProvider::class, $stdout);
            self::assertStringContainsString('renesans/console', $stdout);
            self::assertStringContainsString('app.name', $stdout);
            self::assertStringContainsString('mail.mailer', $stdout);
            self::assertStringContainsString('127.0.0.1:8080', $stdout);
            self::assertStringNotContainsString('super-secret-password', $stdout);
        } finally {
            $this->closeStreams($streams);
            $app->shutdown();
        }
    }

    #[Test]
    public function itReportsConfigCacheStatusWhenConfigured(): void
    {
        $directory = $this->makeTempDirectory();
        $config = new Config([
            'app' => ['name' => 'Demo', 'env' => 'testing'],
            'console' => ['config_cache' => ['path' => 'storage/cache/config.php']],
        ]);
        $app = new Application($directory, $config, new Env());
        $console = new Console();
        $console->add(new AboutCommand($app));
        $streams = $this->makeStreams();

        try {
            $code = $console->run(['bin/console', 'about'], new Output($streams['stdout'], $streams['stderr']));
            $stdout = $this->streamContents($streams['stdout']);

            self::assertSame(0, $code);
            self::assertStringContainsString('not cached', $stdout);
        } finally {
            $this->closeStreams($streams);
        }
    }
}
