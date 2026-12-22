<?php

declare(strict_types=1);

namespace Renesans\StateMachine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\StateMachine\StateMachine;
use Renesans\StateMachine\TransitionContext;

require_once __DIR__ . '/StateMachineTestCase.php';

final class QueueTest extends StateMachineTestCase
{
    #[Test]
    public function nestedFireFromActionIsQueuedAndProcessedAfterCurrentTransition(): void
    {
        $log = [];
        $nestedResult = 'unset';

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->state('c')
            ->onEnter('a', static function () use (&$log): void {
                $log[] = 'enter:a';
            })
            ->onExit('a', static function () use (&$log): void {
                $log[] = 'exit:a';
            })
            ->onEnter('b', static function () use (&$log): void {
                $log[] = 'enter:b';
            })
            ->onExit('b', static function () use (&$log): void {
                $log[] = 'exit:b';
            })
            ->onEnter('c', static function () use (&$log): void {
                $log[] = 'enter:c';
            })
            ->transition('a', 'b', 'go', null, static function (TransitionContext $ctx) use (&$log, &$nestedResult): void {
                $log[] = 'action:go';
                $nestedResult = $ctx->machine->fire('next');
                $log[] = 'after-nested-call';
            })
            ->transition('b', 'c', 'next', null, static function () use (&$log): void {
                $log[] = 'action:next';
            })
            ->build();

        $outer = $machine->fire('go');

        $this->assertNotNull($outer);
        $this->assertSame('a', $outer->from);
        $this->assertSame('b', $outer->to);
        $this->assertSame('go', $outer->event);
        $this->assertNull($nestedResult);
        $this->assertSame('c', $machine->getState());
        $lastTransition = $machine->getLastTransition();
        $this->assertNotNull($lastTransition);
        $this->assertSame('next', $lastTransition->event);
        $this->assertSame([
            'enter:a',
            'exit:a',
            'action:go',
            'after-nested-call',
            'enter:b',
            'exit:b',
            'action:next',
            'enter:c',
        ], $log);
    }

    #[Test]
    public function multipleNestedEventsPreserveOrder(): void
    {
        $log = [];

        $machine = StateMachine::define('s0')
            ->state('s0')
            ->state('s1')
            ->state('s2')
            ->state('s3')
            ->transition('s0', 's1', 'e1', null, static function (TransitionContext $ctx) use (&$log): void {
                $log[] = 'e1:start';
                $ctx->machine->fire('e2');
                $ctx->machine->fire('e3');
                $log[] = 'e1:end';
            })
            ->transition('s1', 's2', 'e2', null, static function () use (&$log): void {
                $log[] = 'e2:action';
            })
            ->transition('s2', 's3', 'e3', null, static function () use (&$log): void {
                $log[] = 'e3:action';
            })
            ->build();

        $result = $machine->fire('e1');

        $this->assertSame('e1', $result?->event);
        $this->assertSame('s3', $machine->getState());
        $this->assertSame('e3', $machine->getLastTransition()?->event);
        $this->assertSame(['e1:start', 'e1:end', 'e2:action', 'e3:action'], $log);
    }

    #[Test]
    public function nestedFireFromExitAndEnterActionsIsQueued(): void
    {
        $log = [];

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->state('c')
            ->onExit('a', static function (TransitionContext $ctx) use (&$log): void {
                $log[] = 'exit:a';
                $ctx->machine->fire('from-exit');
            })
            ->onEnter('b', static function (TransitionContext $ctx) use (&$log): void {
                $log[] = 'enter:b';
                $ctx->machine->fire('from-enter');
            })
            ->onEnter('c', static function (TransitionContext $ctx) use (&$log): void {
                $log[] = 'enter:c:' . $ctx->event;
            })
            ->transition('a', 'b', 'go', null, static function () use (&$log): void {
                $log[] = 'action:go';
            })
            ->transition('b', 'c', 'from-exit', null, static function () use (&$log): void {
                $log[] = 'action:from-exit';
            })
            ->transition('b', 'c', 'from-enter', null, static function () use (&$log): void {
                $log[] = 'action:from-enter';
            })
            ->build();

        $result = $machine->fire('go');

        $this->assertSame('go', $result?->event);
        $this->assertSame('c', $machine->getState());
        $lastTransition = $machine->getLastTransition();
        $this->assertNotNull($lastTransition);
        $this->assertSame('from-exit', $lastTransition->event);
        $this->assertSame('b', $lastTransition->from);
        $this->assertSame([
            'exit:a',
            'action:go',
            'enter:b',
            'action:from-exit',
            'enter:c:from-exit',
        ], $log);
    }

    #[Test]
    public function nestedFireFromGuardIsQueuedAndEvaluatedAfterTransition(): void
    {
        $log = [];

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->state('c')
            ->transition('a', 'b', 'go', static function (TransitionContext $ctx) use (&$log): bool {
                $log[] = 'guard:go';
                $nested = $ctx->machine->fire('after');
                $log[] = 'guard:nested:' . ($nested === null ? 'null' : 'transition');
                return true;
            })
            ->transition('b', 'c', 'after', null, static function () use (&$log): void {
                $log[] = 'action:after';
            })
            ->build();

        $result = $machine->fire('go');

        $this->assertSame('go', $result?->event);
        $this->assertSame('c', $machine->getState());
        $this->assertSame(['guard:go', 'guard:nested:null', 'action:after'], $log);
    }

    #[Test]
    public function onUnhandledReceivesEventPayloadAndMachine(): void
    {
        $received = [];

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->onUnhandled(static function (string $event, mixed $payload, StateMachine $machine) use (&$received): void {
                $received[] = [$event, $payload, $machine->getState(), $machine->isStarted()];
            })
            ->build();

        $result = $machine->fire('missing', ['k' => 'v']);

        $this->assertNull($result);
        $this->assertSame([['missing', ['k' => 'v'], 'idle', true]], $received);
        $this->assertSame('idle', $machine->getState());
    }

    #[Test]
    public function onUnhandledCanFireNestedEvents(): void
    {
        $log = [];
        $nestedResult = 'unset';

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->onUnhandled(static function (string $event, mixed $payload, StateMachine $machine) use (&$log, &$nestedResult): void {
                $log[] = 'unhandled:' . $event;
                if ($event === 'start') {
                    $nestedResult = $machine->fire('finish', $payload);
                    $log[] = 'after-nested';
                }
            })
            ->transition('idle', 'done', 'finish', null, static function () use (&$log): void {
                $log[] = 'action:finish';
            })
            ->build();

        $outer = $machine->fire('start', 'p');

        $this->assertNull($outer);
        $this->assertNull($nestedResult);
        $this->assertSame('done', $machine->getState());
        $this->assertSame(['unhandled:start', 'after-nested', 'action:finish'], $log);
    }

    #[Test]
    public function exceptionInNestedQueuedEventPropagatesAndQueueIsCleared(): void
    {
        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->state('c')
            ->state('d')
            ->transition('a', 'b', 'go', null, static function (TransitionContext $ctx): void {
                $ctx->machine->fire('boom');
                $ctx->machine->fire('never');
            })
            ->transition('b', 'c', 'boom', null, static function (): void {
                throw new \RuntimeException('nested boom');
            })
            ->transition('c', 'd', 'never')
            ->build();

        try {
            $machine->fire('go');
            $this->fail('Expected exception');
        } catch (\RuntimeException $error) {
            $this->assertSame('nested boom', $error->getMessage());
        }

        $this->assertSame('b', $machine->getState());
        $this->assertSame('go', $machine->getLastTransition()?->event);

        $result = $machine->fire('unknown');
        $this->assertNull($result);
        $this->assertSame('b', $machine->getState());
    }
}
