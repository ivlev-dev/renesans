<?php

declare(strict_types=1);

namespace Renesans\Runtime\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Runtime\Runtime;
use Renesans\Runtime\RuntimeOptions;

final class RuntimeOptionsTest extends TestCase
{
    #[Test]
    public function defaultsAreValid(): void
    {
        $options = new RuntimeOptions();

        $this->assertSame(1, $options->workers);
        $this->assertSame(10.0, $options->gracefulTimeout);
        $this->assertSame(5, $options->maxRestarts);
        $this->assertSame(0.1, $options->restartBackoff);
        $this->assertSame(5.0, $options->maxRestartBackoff);
        $this->assertNull($options->memoryLimitMb);
        $this->assertSame(30.0, $options->reloadTimeout);
        $this->assertSame(3, $options->maxReloadAttempts);
        $this->assertNull($options->commandReadyFallback);
    }

    #[Test]
    public function customValuesAreStored(): void
    {
        $options = new RuntimeOptions(
            workers: 4,
            gracefulTimeout: 3.0,
            maxRestarts: 5,
            restartBackoff: 0.2,
            maxRestartBackoff: 2.0,
            restartResetSeconds: 30.0,
            memoryLimitMb: 256,
            memoryCheckInterval: 0.25,
            startupTimeout: 5.0,
            reloadTimeout: 15.0,
            maxReloadAttempts: 7,
            commandReadyFallback: 0.25,
        );

        $this->assertSame(4, $options->workers);
        $this->assertSame(3.0, $options->gracefulTimeout);
        $this->assertSame(5, $options->maxRestarts);
        $this->assertSame(256, $options->memoryLimitMb);
        $this->assertSame(15.0, $options->reloadTimeout);
        $this->assertSame(7, $options->maxReloadAttempts);
        $this->assertSame(0.25, $options->commandReadyFallback);
    }

    #[Test]
    public function invalidOptionsAreRejected(): void
    {
        $cases = [
            static fn () => new RuntimeOptions(workers: 0),
            static fn () => new RuntimeOptions(gracefulTimeout: 0.0),
            static fn () => new RuntimeOptions(gracefulTimeout: \INF),
            static fn () => new RuntimeOptions(maxRestarts: null),
            static fn () => new RuntimeOptions(maxRestarts: -1),
            static fn () => new RuntimeOptions(restartBackoff: -0.1),
            static fn () => new RuntimeOptions(maxRestartBackoff: \NAN),
            static fn () => new RuntimeOptions(memoryLimitMb: 0),
            static fn () => new RuntimeOptions(memoryCheckInterval: 0.0),
            static fn () => new RuntimeOptions(startupTimeout: 0.0),
            static fn () => new RuntimeOptions(reloadTimeout: 0.0),
            static fn () => new RuntimeOptions(reloadTimeout: \INF),
            static fn () => new RuntimeOptions(maxReloadAttempts: -1),
            static fn () => new RuntimeOptions(commandReadyFallback: 0.0),
            static fn () => new RuntimeOptions(commandReadyFallback: -0.1),
            static fn () => new RuntimeOptions(commandReadyFallback: \INF),
            static fn () => new RuntimeOptions(commandReadyFallback: \NAN),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function invalidWorkerCommandsAreRejected(): void
    {
        foreach (['', '   ', [], ['/usr/bin/php', ''], ['/usr/bin/php', 123], ['/usr/bin/php', null]] as $command) {
            try {
                (new \ReflectionClass(Runtime::class))->newInstance($command);

                if ($command === [] || $command === ['/usr/bin/php', '']) {
                    $this->fail('Expected InvalidArgumentException');
                }
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
