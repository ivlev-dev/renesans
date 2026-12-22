<?php

declare(strict_types=1);

namespace Renesans\Logger\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\EventLoop\Loop;
use Renesans\Logger\Exception\LoggerException;
use Renesans\Logger\LineFormatter;
use Renesans\Logger\Logger;
use Renesans\Bindings\Logger\LoggerServiceProvider;
use Renesans\Logger\StreamHandler;

final class LoggerServiceProviderTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function setUp(): void
    {
        Loop::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();

        foreach ($this->paths as $path) {
            $this->removePath($path);
        }

        $this->paths = [];
    }

    private function tempDir(): string
    {
        $path = sys_get_temp_dir() . '/renesans-logger-app-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    private function tempFile(): string
    {
        $path = sys_get_temp_dir() . '/renesans-logger-provider-' . bin2hex(random_bytes(8)) . '.log';
        $this->paths[] = $path;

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

            rmdir($path);

            return;
        }

        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config): Application
    {
        $app = new Application($this->tempDir(), new Config($config));
        $app->register(new LoggerServiceProvider());
        $app->boot();

        return $app;
    }

    #[Test]
    public function itResolvesSameSingletonViaLoggerAndPsrInterface(): void
    {
        $app = $this->app([]);
        $logger = $app->get(Logger::class);
        $interface = $app->get(LoggerInterface::class);

        self::assertInstanceOf(Logger::class, $logger);
        self::assertSame($logger, $interface);
        self::assertSame('app', $logger->getChannel());
        self::assertCount(1, $logger->getHandlers());

        $handler = $logger->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        self::assertSame('debug', $handler->getMinLevel());
        self::assertInstanceOf(LineFormatter::class, $handler->getFormatter());
        self::assertSame(LineFormatter::DEFAULT_FORMAT, $handler->getFormatter()->getFormat());
        self::assertSame(STDERR, $this->handlerStream($handler));
    }

    #[Test]
    public function itBuildsLoggerFromConfigurationWithMultipleHandlers(): void
    {
        $first = $this->tempFile();
        $second = $this->tempFile();
        $app = $this->app([
            'logging' => [
                'channel' => 'custom',
                'level' => 'warning',
                'format' => '{level}|{message}',
                'handlers' => [
                    ['stream' => $first],
                    [
                        'stream' => $second,
                        'level' => 'error',
                        'format' => '{channel}:{level}:{message}:{context}',
                    ],
                ],
            ],
        ]);

        $logger = $app->get(LoggerInterface::class);

        self::assertSame('custom', $logger->getChannel());
        $handlers = $logger->getHandlers();
        self::assertCount(2, $handlers);
        self::assertSame('warning', $handlers[0]->getMinLevel());
        self::assertSame('{level}|{message}', $handlers[0]->getFormatter()->getFormat());
        self::assertSame('error', $handlers[1]->getMinLevel());
        self::assertSame('{channel}:{level}:{message}:{context}', $handlers[1]->getFormatter()->getFormat());

        $logger->debug('debug');
        $logger->warning('warn', ['a' => 1]);
        $logger->error('err', ['b' => 2]);
        $app->shutdown();

        self::assertSame("WARNING|warn\nERROR|err\n", file_get_contents($first));
        self::assertSame(
            "custom:ERROR:err:{\"b\":2}\n",
            file_get_contents($second),
        );
        self::assertFalse(is_resource($this->handlerStream($handlers[0])));
        self::assertFalse(is_resource($this->handlerStream($handlers[1])));
    }

    #[Test]
    public function itTreatsEmptyHandlersArrayAsDefaultHandler(): void
    {
        $app = $this->app([
            'logging' => [
                'level' => 'error',
                'format' => '{message}',
                'handlers' => [],
            ],
        ]);

        $logger = $app->get(Logger::class);
        $handler = $logger->getHandlers()[0];

        self::assertCount(1, $logger->getHandlers());
        self::assertSame('error', $handler->getMinLevel());
        self::assertSame('{message}', $handler->getFormatter()->getFormat());
        self::assertSame(STDERR, $this->handlerStream($handler));
    }

    #[Test]
    public function itClosesFileHandlersOnShutdownAndKeepsExternalResourcesOpen(): void
    {
        $path = $this->tempFile();
        $external = fopen('php://memory', 'r+');
        $app = $this->app([
            'logging' => [
                'handlers' => [
                    ['stream' => $path, 'format' => '{message}'],
                    ['stream' => $external, 'format' => '{message}'],
                ],
            ],
        ]);

        $logger = $app->get(Logger::class);
        $logger->info('hello');

        $handlers = $logger->getHandlers();
        $handlerStream = $this->handlerStream($handlers[0]);
        self::assertTrue(is_resource($handlerStream));
        $app->shutdown();

        self::assertFalse(is_resource($this->handlerStream($handlers[0])));
        self::assertTrue(is_resource($external));
        self::assertSame("hello\n", file_get_contents($path));

        $handlers[0]->close();
        $handlers[1]->close();
        fclose($external);
    }

    #[Test]
    public function itDoesNotRequireResolvingLoggerBeforeShutdown(): void
    {
        $app = $this->app(['logging' => ['channel' => 'never-used']]);
        $app->shutdown();

        self::assertTrue($app->isShutdown());
    }

    #[Test]
    public function itBootDoesNothing(): void
    {
        $app = new Application($this->tempDir(), new Config([]));
        $provider = new LoggerServiceProvider();
        $provider->register($app);
        $provider->boot($app);

        self::assertTrue($app->has(Logger::class));
        self::assertInstanceOf(Logger::class, $app->get(Logger::class));
    }

    #[Test]
    public function itRejectsInvalidConfiguration(): void
    {
        $cases = [
            ['logging' => ['channel' => 123]],
            ['logging' => ['channel' => '']],
            ['logging' => ['level' => 123]],
            ['logging' => ['level' => 'verbose']],
            ['logging' => ['format' => []]],
            ['logging' => ['handlers' => 'not-array']],
            ['logging' => ['handlers' => null]],
            ['logging' => ['handlers' => [123]]],
            ['logging' => ['handlers' => [['stream' => 123]]]],
            ['logging' => ['handlers' => [['stream' => '']]]],
            ['logging' => ['handlers' => [['level' => 123]]]],
            ['logging' => ['handlers' => [['level' => 'trace']]]],
            ['logging' => ['handlers' => [['format' => 123]]]],
        ];

        foreach ($cases as $config) {
            $app = $this->app($config);

            try {
                $app->get(Logger::class);
                self::fail('Expected LoggerException for config: ' . json_encode($config));
            } catch (\Throwable $error) {
                self::assertInstanceOf(LoggerException::class, $error);
            }
        }
    }

    private function handlerStream(StreamHandler $handler): mixed
    {
        $property = new ReflectionProperty(StreamHandler::class, 'stream');

        return $property->getValue($handler);
    }
}
