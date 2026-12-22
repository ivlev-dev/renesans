<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

require_once __DIR__ . '/CoroutineTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\delay;

final class ContextTest extends CoroutineTestCase
{
    #[Test]
    public function twoCoroutinesOnDifferentLoopsSeeTheirOwnLoopInterleaved(): void
    {
        $loopA = new EventLoop();
        $loopB = new EventLoop();
        $events = [];

        $coroutineA = Coroutine::createOn($loopA, static function () use (&$events, $loopA, $loopB): string {
            $events[] = ['a-start', Loop::get() === $loopA];
            delay(0.002);
            $events[] = ['a-resumed', Loop::get() === $loopA];

            $nested = Loop::scoped($loopB, static function () use ($loopB, $loopA): array {
                $insideB = Loop::get() === $loopB;
                delay(0);
                $afterDelayB = Loop::get() === $loopB;

                try {
                    Loop::scoped($loopA, static function (): never {
                        throw new \RuntimeException('nested failure');
                    });
                } catch (\RuntimeException) {
                }

                return [$insideB, $afterDelayB, Loop::get() === $loopB];
            });

            $events[] = ['a-nested', $nested, Loop::get() === $loopA];
            delay(0);

            return Loop::get() === $loopA ? 'a-ok' : 'a-wrong';
        });

        $coroutineB = Coroutine::createOn($loopB, static function () use (&$events, $loopB): string {
            $events[] = ['b-start', Loop::get() === $loopB];
            delay(0.001);
            $events[] = ['b-resumed', Loop::get() === $loopB];
            delay(0);

            return Loop::get() === $loopB ? 'b-ok' : 'b-wrong';
        });

        $this->driveLoops($loopA, $loopB);

        $this->assertSame('a-ok', $coroutineA->getFuture()->await());
        $this->assertSame('b-ok', $coroutineB->getFuture()->await());
        $this->assertContains(['a-start', true], $events);
        $this->assertContains(['b-start', true], $events);
        $this->assertContains(['a-resumed', true], $events);
        $this->assertContains(['b-resumed', true], $events);
        $this->assertContains(['a-nested', [true, true, true], true], $events);
        $this->assertTrue($loopA->isIdle());
        $this->assertTrue($loopB->isIdle());
    }

    #[Test]
    public function coroutineContextRestoredAfterException(): void
    {
        $loopA = $this->loop;
        $loopB = new EventLoop();
        $seen = [];

        $coroutine = Coroutine::createOn($loopB, static function () use (&$seen, $loopB): never {
            $seen[] = Loop::get() === $loopB;
            throw new \RuntimeException('coroutine failure');
        });

        $this->driveLoops($loopA, $loopB);

        $this->assertTrue($coroutine->isTerminated());
        $this->assertTrue($coroutine->getFuture()->isRejected());
        $this->assertSame([true], $seen);
        $this->assertNull(Coroutine::getCurrent());
        $this->assertSame($loopA, Loop::get());
    }

    #[Test]
    public function foreignFiberDoesNotInheritCurrentCoroutine(): void
    {
        $seen = [];
        $foreign = new \Fiber(static function () use (&$seen): void {
            $seen['foreign'] = Coroutine::getCurrent();
        });

        $coroutine = Coroutine::createOn($this->loop, static function () use ($foreign, &$seen): int {
            $seen['coroutine'] = Coroutine::getCurrent();
            $foreign->start();
            $seen['after-foreign'] = Coroutine::getCurrent();

            return 7;
        });

        $this->runLoop();

        $this->assertSame(7, $coroutine->getFuture()->await());
        $this->assertSame($seen['coroutine'], $seen['after-foreign']);
        $this->assertSame($seen['coroutine'], $coroutine);
        $this->assertNull($seen['foreign']);
        $this->assertNull(Coroutine::getCurrent());
    }

    #[Test]
    public function completedCoroutineIsReleasedByContextMap(): void
    {
        \gc_collect_cycles();
        $weakCoroutine = null;
        $coroutine = Coroutine::createOn($this->loop, static function () use (&$weakCoroutine): int {
            $current = Coroutine::getCurrent();
            $weakCoroutine = $current !== null ? \WeakReference::create($current) : null;

            return 1;
        });

        $this->runLoop();
        $this->assertSame(1, $coroutine->getFuture()->await());
        $this->assertSame($this->loop, Loop::get());

        unset($coroutine);
        \gc_collect_cycles();
        $this->assertNotNull($weakCoroutine);
        $this->assertNull($weakCoroutine->get());
        $this->assertNull(Coroutine::getCurrent());
        $this->assertSame($this->loop, Loop::get());
    }

    private function driveLoops(EventLoop ...$loops): void
    {
        $deadline = \hrtime(true) + 2_000_000_000;

        while (true) {
            $busy = false;

            foreach ($loops as $loop) {
                if ($loop->isIdle()) {
                    continue;
                }

                $busy = true;

                if (\hrtime(true) >= $deadline) {
                    $this->fail('Event loops did not become idle in time');
                }

                $loop->runOnce(Duration::fromMilliseconds(1));
            }

            if (!$busy) {
                return;
            }
        }
    }
}
