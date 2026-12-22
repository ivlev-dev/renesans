<?php

declare(strict_types=1);

namespace Renesans\DI\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';
require_once __DIR__ . '/ContainerTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\DI\Container;
use Renesans\DI\Exception\CoroutineRequiredException;
use Renesans\DI\Exception\UnresolvableParameterException;
use Renesans\DI\Tests\Fixtures\AsyncDep;
use Renesans\DI\Tests\Fixtures\CallableTargets;
use Renesans\DI\Tests\Fixtures\ChildCaller;
use Renesans\DI\Tests\Fixtures\InvokableHandler;
use Renesans\DI\Tests\Fixtures\Logger;
use Renesans\DI\Tests\Fixtures\LoggerInterface;
use Renesans\DI\Tests\Fixtures\ParentTypeTarget;
use Renesans\DI\Tests\Fixtures\SelfParamTarget;
use Renesans\DI\Tests\Fixtures\SimpleService;

final class InvokeTest extends ContainerTestCase
{
    #[Test]
    public function itInvokesClosuresWithAutowiringAndOverrides(): void
    {
        $container = new Container();
        $logger = new Logger();
        $container->value(LoggerInterface::class, $logger);

        $result = $container->invoke(
            static function (LoggerInterface $givenLogger, int $count, string $label = 'x'): string {
                return ($givenLogger instanceof Logger ? 'logger' : 'other') . ':' . $count . ':' . $label;
            },
            ['count' => 4, 'label' => 'ok'],
        );

        self::assertSame('logger:4:ok', $result);

        $defaulted = $container->invoke(
            static fn (int $value = 9): int => $value * 2,
        );
        self::assertSame(18, $defaulted);
    }

    #[Test]
    public function itInvokesAllCallableForms(): void
    {
        $container = new Container();
        $container->value(LoggerInterface::class, new Logger());

        $target = new CallableTargets();

        self::assertSame(
            'static:!',
            $container->invoke([CallableTargets::class, 'staticMethod']),
        );
        self::assertSame(
            'static:~',
            $container->invoke('Renesans\\DI\\Tests\\Fixtures\\CallableTargets::staticMethod', ['suffix' => '~']),
        );
        self::assertSame(
            'instance:?',
            $container->invoke([$target, 'instanceMethod']),
        );
        self::assertSame(
            'instance:#',
            $container->invoke([$target, 'instanceMethod'], ['suffix' => '#']),
        );
        self::assertSame(
            'instance:auto',
            $container->invoke('Renesans\\DI\\Tests\\Fixtures\\CallableTargets::instanceMethod', ['suffix' => 'auto']),
        );
        self::assertSame(2, $container->invoke(new InvokableHandler()));
        self::assertSame(2, $container->invoke(new InvokableHandler(), ['value' => 1]));
        self::assertSame('function:7', $container->invoke('Renesans\\DI\\Tests\\Fixtures\\fixture_function'));
        self::assertSame(15, $container->invoke(fn (int $x = 15): int => $x));
    }

    #[Test]
    public function itAwaitsFutureReturnedByInvokedCallableInsideCoroutine(): void
    {
        $container = new Container();

        $result = $this->runInCoroutine(static function () use ($container): string {
            return (string) $container->invoke(static function (): Future {
                $deferred = new Deferred();
                $deferred->resolve('async-result');

                return $deferred->getFuture();
            });
        });

        self::assertSame('async-result', $result);
    }

    #[Test]
    public function itThrowsWhenInvokedCallableReturnsFutureOutsideCoroutine(): void
    {
        $container = new Container();

        $this->expectException(CoroutineRequiredException::class);
        $container->invoke(static function (): Future {
            $deferred = new Deferred();
            $deferred->resolve('async-result');

            return $deferred->getFuture();
        });
    }

    #[Test]
    public function itResolvesAsyncDependenciesOfInvokeInsideCoroutine(): void
    {
        $container = new Container();
        $container->factory(AsyncDep::class, static function (): Future {
            $deferred = new Deferred();
            $deferred->resolve(new AsyncDep('dep'));

            return $deferred->getFuture();
        });

        $result = $this->runInCoroutine(static function () use ($container): string {
            return (string) $container->invoke(
                static fn (AsyncDep $dep): string => 'got:' . $dep->value,
            );
        });

        self::assertSame('got:dep', $result);

        try {
            $container->invoke(static fn (AsyncDep $dep): string => 'got:' . $dep->value);
            self::fail('Expected CoroutineRequiredException');
        } catch (CoroutineRequiredException $exception) {
            self::assertStringContainsString('requires a coroutine', $exception->getMessage());
        }
    }

    #[Test]
    public function itResolvesSelfAndParentTypesForInvoke(): void
    {
        $container = new Container();
        $receiver = new SelfParamTarget();

        $other = $container->invoke([$receiver, 'withSelf']);
        self::assertInstanceOf(SelfParamTarget::class, $other);
        self::assertNotSame($receiver, $other);

        $parent = $container->invoke([new ChildCaller(), 'needsParent']);
        self::assertInstanceOf(ParentTypeTarget::class, $parent);
    }

    #[Test]
    public function itHonoursInjectAttributeInFunctions(): void
    {
        $container = new Container();
        $custom = new Logger();
        $container->value('custom.logger', $custom);

        self::assertSame(
            $custom,
            $container->invoke('Renesans\\DI\\Tests\\Fixtures\\fixture_inject_function'),
        );
    }

    #[Test]
    public function itThrowsForMissingRequiredOverrideParameter(): void
    {
        $container = new Container();

        $this->expectException(UnresolvableParameterException::class);
        $container->invoke(static fn (int $required): int => $required);
    }

    #[Test]
    public function itInvokesFunctionNamedByFullyQualifiedString(): void
    {
        $container = new Container();
        $container->value(LoggerInterface::class, new Logger());

        $result = $container->invoke('Renesans\\DI\\Tests\\Fixtures\\fixture_function');

        self::assertSame('function:7', $result);
    }

    #[Test]
    public function itResolvesClassStringInstanceMethodThroughContainer(): void
    {
        $container = new Container();
        $container->value(LoggerInterface::class, new Logger());
        $container->singleton(SimpleService::class, SimpleService::class);

        $result = $container->invoke(
            [CallableTargets::class, 'instanceMethod'],
            ['suffix' => 'container'],
        );

        self::assertSame('instance:container', $result);
    }
}
