<?php

declare(strict_types=1);

namespace Renesans\DevServer\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\DevServer\DevServerOptions;

final class DevServerOptionsTest extends TestCase
{
    #[Test]
    public function itHasReasonableDefaults(): void
    {
        $options = new DevServerOptions();

        self::assertSame([], $options->watchPaths);
        self::assertContains('vendor', $options->ignorePatterns);
        self::assertContains('node_modules', $options->ignorePatterns);
        self::assertContains('.git', $options->ignorePatterns);
        self::assertSame(['php'], $options->extensions);
        self::assertSame(150, $options->debounceMs);
        self::assertSame(0, $options->restartDelayMs);
        self::assertSame(5.0, $options->stopTimeoutSeconds);
        self::assertSame(SIGTERM, $options->signal);
        self::assertNull($options->workingDirectory);
        self::assertSame([], $options->env);
        self::assertTrue($options->inheritEnv);
        self::assertTrue($options->restartOnStart);
        self::assertFalse($options->clearScreen);
        self::assertFalse($options->verbose);
        self::assertNull($options->maxRestarts);
        self::assertFalse($options->restartOnCrash);
    }

    #[Test]
    public function itRejectsNegativeDebounce(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(debounceMs: -1);
    }

    #[Test]
    public function itRejectsNegativeRestartDelay(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(restartDelayMs: -5);
    }

    #[Test]
    public function itRejectsNonPositiveStopTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(stopTimeoutSeconds: 0.0);
    }

    #[Test]
    public function itRejectsInvalidSignal(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(signal: 0);
    }

    #[Test]
    public function itRejectsNegativeMaxRestarts(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(maxRestarts: -1);
    }

    #[Test]
    public function itRejectsEmptyWorkingDirectory(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(workingDirectory: '  ');
    }

    #[Test]
    public function itRejectsEmptyWatchPath(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(watchPaths: ['']);
    }

    #[Test]
    public function itRejectsEmptyIgnorePattern(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(ignorePatterns: ['']);
    }

    #[Test]
    public function itRejectsInvalidIgnoreRegex(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(ignorePatterns: ['/[/']);
    }

    #[Test]
    public function itRejectsEmptyExtension(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(extensions: ['.']);
    }

    #[Test]
    public function itRejectsEmptyEnvName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServerOptions(env: ['' => 'value']);
    }
}
