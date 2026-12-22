<?php

declare(strict_types=1);

namespace Renesans\Database\Tests;

require_once __DIR__ . '/DatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Coroutine;
use Renesans\Database\CoroutineRunner;

use function Renesans\Coroutine\delay;

final class CoroutineRunnerTest extends DatabaseTestCase
{
    #[Test]
    public function itRunsCallbackAndReturnsResult(): void
    {
        $result = CoroutineRunner::run(static fn (): string => 'result', $this->loop);

        self::assertSame('result', $result);
    }

    #[Test]
    public function itRunsCallbackWithAsyncOperations(): void
    {
        $result = CoroutineRunner::run(static function (): string {
            delay(0.01);

            return 'delayed';
        }, $this->loop);

        self::assertSame('delayed', $result);
    }

    #[Test]
    public function itPropagatesExceptionsFromCallback(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');

        CoroutineRunner::run(static function (): never {
            delay(0.01);
            throw new \RuntimeException('boom');
        }, $this->loop);
    }

    #[Test]
    public function itCallsCallbackDirectlyInsideCoroutine(): void
    {
        $result = $this->runInCoroutine(function (): array {
            $current = Coroutine::getCurrent();
            $value = CoroutineRunner::run(static function () use ($current): int {
                self::assertSame($current, Coroutine::getCurrent());

                return 42;
            }, $this->loop);

            return [$value, $current === Coroutine::getCurrent()];
        });

        self::assertSame([42, true], $result);
    }

    #[Test]
    public function itThrowsLogicExceptionWhenLoopIsRunningOutsideCoroutine(): void
    {
        $caught = null;
        $this->loop->queue(function () use (&$caught): void {
            try {
                CoroutineRunner::run(static fn (): int => 1, $this->loop);
            } catch (\LogicException $error) {
                $caught = $error;
            }
        });

        $this->loop->run();

        self::assertInstanceOf(\LogicException::class, $caught);
    }
}
