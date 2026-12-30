<?php

declare(strict_types=1);

namespace Renesans\StateMachine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\StateMachine\StateMachine;
use Renesans\StateMachine\TransitionContext;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/StateMachineTestCase.php';

final class StressTest extends StateMachineTestCase
{
    #[Test]
    public function tenThousandSynchronousTransitionsRemainConsistent(): void
    {
        $count = 0;

        $machine = StateMachine::define('left')
            ->state('left')
            ->state('right')
            ->transition('left', 'right', 'flip', null, static function () use (&$count): void {
                $count++;
            })
            ->transition('right', 'left', 'flip', null, static function () use (&$count): void {
                $count++;
            })
            ->build();

        for ($i = 0; $i < 10_000; $i++) {
            $transition = $machine->fire('flip');
            $this->assertNotNull($transition);
        }

        $this->assertSame(10_000, $count);
        $this->assertSame('left', $machine->getState());
        $lastTransition = $machine->getLastTransition();
        $this->assertNotNull($lastTransition);
        $this->assertSame(1, $lastTransition->order);
        $this->assertSame('right', $lastTransition->from);
        $this->assertLoopIdle();
    }

    #[Test]
    public function hundredCoroutinesEachFiringHundredAsyncEvents(): void
    {
        $count = 0;

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->maxTransitions(10_000)
            ->transition('a', 'b', 'tick', null, static function (TransitionContext $ctx) use (&$count) {
                return async(static function () use (&$count): void {
                    delay(0);
                    $count++;
                });
            })
            ->transition('b', 'a', 'tick', null, static function (TransitionContext $ctx) use (&$count) {
                return async(static function () use (&$count): void {
                    delay(0);
                    $count++;
                });
            })
            ->build();

        $futures = [];
        for ($worker = 0; $worker < 100; $worker++) {
            $futures[] = async(static function () use ($machine): int {
                $done = 0;
                for ($i = 0; $i < 100; $i++) {
                    if ($machine->fire('tick') !== null) {
                        $done++;
                    }
                }
                return $done;
            });
        }

        $this->runLoop(20.0);
        $total = 0;
        foreach ($futures as $future) {
            $total += $future->await();
        }

        $this->assertSame(10_000, $total);
        $this->assertSame(10_000, $count);
        $this->assertSame('a', $machine->getState());
        $this->assertLoopIdle();
    }
}
