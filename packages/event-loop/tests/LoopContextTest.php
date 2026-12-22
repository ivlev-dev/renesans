<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

final class LoopContextTest extends TestCase
{
    protected function setUp(): void
    {
        Loop::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    #[Test]
    public function scopedOverridesAndRestoresNestedLoops(): void
    {
        $default = Loop::get();
        $outer = new EventLoop();
        $inner = new EventLoop();

        $result = Loop::scoped($outer, static function () use ($outer, $inner): array {
            $seen = [Loop::get() === $outer];

            $nested = Loop::scoped($inner, static function () use ($inner): bool {
                return Loop::get() === $inner;
            });

            $seen[] = $nested;
            $seen[] = Loop::get() === $outer;

            return $seen;
        });

        $this->assertSame([true, true, true], $result);
        $this->assertSame($default, Loop::get());
    }

    #[Test]
    public function scopedPassesArgumentsAndReturnsValue(): void
    {
        $loop = new EventLoop();

        $value = Loop::scoped($loop, static function (string $a, int $b): string {
            return $a . $b;
        }, 'v', 7);

        $this->assertSame('v7', $value);
    }

    #[Test]
    public function scopedRestoresContextAfterException(): void
    {
        $default = Loop::get();
        $outer = new EventLoop();
        $inner = new EventLoop();

        Loop::scoped($outer, static function () use ($outer, $inner): void {
            try {
                Loop::scoped($inner, static function (): never {
                    throw new \RuntimeException('inner failure');
                });
            } catch (\RuntimeException $error) {
                self::assertSame('inner failure', $error->getMessage());
            }

            self::assertSame($outer, Loop::get());
        });

        $this->assertSame($default, Loop::get());
    }

    #[Test]
    public function scopedProxyMethodsUseScopedLoopOnly(): void
    {
        $default = Loop::get();
        $scoped = new EventLoop();
        $state = new class () {
            public bool $queueCalled = false;

            public bool $defaultCalled = false;
        };

        Loop::scoped($scoped, static function () use ($scoped, $state): void {
            Loop::queue(static function () use ($state): void {
                $state->queueCalled = true;
            });

            self::assertSame($scoped, Loop::get());
        });

        Loop::queue(static function () use ($state): void {
            $state->defaultCalled = true;
        });

        $this->assertFalse($state->queueCalled);
        $this->assertTrue($scoped->runOnce());
        $this->assertTrue($state->queueCalled);
        $this->assertFalse($state->defaultCalled);
        $this->assertTrue($scoped->isIdle());
        $this->assertFalse($default->isIdle());

        $this->assertTrue($default->runOnce());
        $this->assertTrue($state->defaultCalled);
        $this->assertTrue($default->isIdle());
    }

    #[Test]
    public function scopedContextIsIsolatedPerFiberWhileSuspended(): void
    {
        $default = Loop::get();
        $loopA = new EventLoop();
        $loopB = new EventLoop();
        $seen = [];

        $fiberA = new \Fiber(static function () use ($loopA, &$seen): void {
            Loop::scoped($loopA, static function () use ($loopA, &$seen): void {
                $seen['a-before'] = Loop::get() === $loopA;
                \Fiber::suspend();
                $seen['a-after'] = Loop::get() === $loopA;
            });
        });
        $fiberB = new \Fiber(static function () use ($loopB, &$seen): void {
            Loop::scoped($loopB, static function () use ($loopB, &$seen): void {
                $seen['b-before'] = Loop::get() === $loopB;
                \Fiber::suspend();
                $seen['b-after'] = Loop::get() === $loopB;
            });
        });

        $fiberA->start();
        $fiberB->start();
        $this->assertSame($default, Loop::get());

        $fiberA->resume();
        $fiberB->resume();

        $this->assertSame(
            ['a-before' => true, 'b-before' => true, 'a-after' => true, 'b-after' => true],
            $seen,
        );
        $this->assertSame($default, Loop::get());
    }

    #[Test]
    public function fiberContextReleasesLoopAfterScopeEnds(): void
    {
        $loop = new EventLoop();
        $weak = \WeakReference::create($loop);
        $fiber = new \Fiber(static function () use ($loop): void {
            Loop::scoped($loop, static function (): void {
                \Fiber::suspend();
            });
        });

        $fiber->start();
        unset($loop);
        \gc_collect_cycles();
        $this->assertNotNull($weak->get());

        $fiber->resume();
        \gc_collect_cycles();
        $this->assertNull($weak->get());

        unset($fiber);
        $this->assertSame(Loop::get(), Loop::get());
    }

    #[Test]
    public function resetInsideScopeOnlyResetsFallbackDefault(): void
    {
        $initialDefault = Loop::get();
        $scoped = new EventLoop();

        $inside = Loop::scoped($scoped, static function () use ($scoped): array {
            Loop::reset();

            return [Loop::get() === $scoped];
        });

        $this->assertSame([true], $inside);
        $this->assertNotSame($initialDefault, Loop::get());
    }

    #[Test]
    public function setDefaultDoesNotOverrideActiveScope(): void
    {
        $outer = new EventLoop();
        $other = new EventLoop();
        $initial = Loop::get();

        Loop::scoped($outer, static function () use ($outer, $other): void {
            Loop::set($other);
            self::assertSame($outer, Loop::get());
        });

        $this->assertSame($other, Loop::get());
        Loop::reset();
        $this->assertNotSame($initial, Loop::get());
    }
}
