<?php

declare(strict_types=1);

namespace Renesans\DI\Tests\Fixtures;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\DI\AsyncDisposableInterface;
use Renesans\DI\Attribute\Inject;
use Renesans\DI\Attribute\Scoped;
use Renesans\DI\Attribute\Singleton;
use Renesans\DI\Attribute\Transient;
use Renesans\DI\DisposableInterface;

interface LoggerInterface
{
    public function log(string $message): void;
}

final class Logger implements LoggerInterface
{
    /** @var list<string> */
    public array $messages = [];

    public function log(string $message): void
    {
        $this->messages[] = $message;
    }
}

final class SimpleService
{
}

final class ServiceWithDeps
{
    public function __construct(
        public readonly LoggerInterface $logger,
        public readonly SimpleService $simple,
    ) {
    }
}

final class ServiceWithDefaults
{
    public function __construct(
        public readonly ?LoggerInterface $logger = null,
        public readonly int $count = 5,
        public readonly string $name = 'default',
    ) {
    }
}

final class PromotedService
{
    public function __construct(
        public readonly LoggerInterface $logger,
        public readonly int $port = 8080,
    ) {
    }
}

final class ServiceWithBuiltin
{
    public function __construct(
        public readonly int $number,
    ) {
    }
}

final class ServiceWithVariadic
{
    /** @var list<LoggerInterface> */
    public readonly array $loggers;

    public function __construct(LoggerInterface ...$loggers)
    {
        $this->loggers = array_values($loggers);
    }
}

final class ServiceWithInjectId
{
    public function __construct(
        #[Inject('custom.logger')]
        public readonly LoggerInterface $logger,
        public readonly SimpleService $simple,
    ) {
    }
}

final class ServiceWithInjectType
{
    public function __construct(
        #[Inject]
        public readonly LoggerInterface $logger,
    ) {
    }
}

final class ServiceWithInjectBuiltinDefault
{
    public function __construct(
        #[Inject]
        public readonly int $value = 42,
    ) {
    }
}

final class ServiceWithMissingInjectId
{
    public function __construct(
        #[Inject('missing.logger')]
        public readonly LoggerInterface $logger,
    ) {
    }
}

abstract class AbstractService
{
}

interface UnboundInterface
{
}

interface OtherUnboundInterface
{
}

final class UnionService
{
    public function __construct(
        public readonly SimpleService|UnboundInterface $dependency,
    ) {
    }
}

final class UnionDefaultService
{
    public function __construct(
        public readonly UnboundInterface|OtherUnboundInterface|null $dependency = null,
    ) {
    }
}

final class UnionBuiltinDefault
{
    public function __construct(
        public readonly int|string $value = 'fallback',
    ) {
    }
}

final class UnionFailService
{
    public function __construct(
        public readonly UnboundInterface|OtherUnboundInterface $dependency,
    ) {
    }
}

interface CountableInterface
{
    public function count(): int;
}

final class IntersectionService
{
    public function __construct(
        public readonly LoggerInterface&CountableInterface $dependency,
    ) {
    }
}

final class IntersectionDefaultService
{
    public function __construct(
        public readonly (LoggerInterface&CountableInterface)|null $dependency = null,
    ) {
    }
}

#[Singleton]
final class AttributeSingleton
{
}

#[Scoped]
final class AttributeScoped
{
}

#[Transient]
final class AttributeTransient
{
}

final class SelfParamTarget
{
    public function withSelf(self $other): self
    {
        return $other;
    }
}

class ParentTypeTarget
{
}

final class ChildCaller extends ParentTypeTarget
{
    public function needsParent(parent $parent): ParentTypeTarget
    {
        return $parent;
    }
}

final class CallableTargets
{
    public static function staticMethod(LoggerInterface $logger, string $suffix = '!'): string
    {
        return 'static:' . $suffix;
    }

    public function instanceMethod(LoggerInterface $logger, SimpleService $simple, string $suffix = '?'): string
    {
        return 'instance:' . $suffix;
    }
}

final class InvokableHandler
{
    public function __invoke(LoggerInterface $logger, int $value = 1): int
    {
        return $value + 1;
    }
}

final class InvokableFactory
{
    public function __construct(
        public readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(int $value = 10): string
    {
        return 'invokable:' . $value;
    }
}

final class FactoryProduct
{
    public function __construct(
        public readonly LoggerInterface $logger,
        public readonly string $label,
    ) {
    }
}

final class CycleA
{
    public function __construct(public readonly CycleB $b)
    {
    }
}

final class CycleB
{
    public function __construct(public readonly CycleA $a)
    {
    }
}

final class SelfCycle
{
    public function __construct(public readonly SelfCycle $self)
    {
    }
}

interface CycleContract
{
}

final class CycleImpl implements CycleContract
{
    public function __construct(public readonly CycleContract $contract)
    {
    }
}

final class AsyncDep
{
    public function __construct(public readonly string $value)
    {
    }
}

final class ConsumerOfAsync
{
    public function __construct(public readonly AsyncDep $dep)
    {
    }
}

final class DisposalRecorder
{
    /** @var list<string> */
    public array $events = [];

    public function add(string $event): void
    {
        $this->events[] = $event;
    }
}

final class SyncDisposable implements DisposableInterface
{
    public function __construct(
        private readonly DisposalRecorder $recorder,
        private readonly string $name,
    ) {
    }

    public function dispose(): void
    {
        $this->recorder->add('dispose:' . $this->name);
    }
}

final class AsyncDisposableOnly implements AsyncDisposableInterface
{
    public function __construct(
        private readonly DisposalRecorder $recorder,
        private readonly string $name,
        private readonly float $delay = 0.001,
    ) {
    }

    public function disposeAsync(): Future
    {
        $this->recorder->add('async-start:' . $this->name);
        $loop = Coroutine::getCurrent()?->getLoop();
        $deferred = new Deferred($loop);
        $delay = $this->delay;
        $recorder = $this->recorder;
        $name = $this->name;
        $target = $deferred;

        if ($loop !== null) {
            $loop->delay($delay, static function () use ($target, $recorder, $name): void {
                $recorder->add('async-done:' . $name);
                $target->resolve(null);
            });
        } else {
            $recorder->add('async-done:' . $name);
            $deferred->resolve(null);
        }

        return $deferred->getFuture();
    }
}

final class BothDisposable implements DisposableInterface, AsyncDisposableInterface
{
    public function __construct(
        private readonly DisposalRecorder $recorder,
        private readonly string $name,
    ) {
    }

    public function dispose(): void
    {
        $this->recorder->add('dispose:' . $this->name);
    }

    public function disposeAsync(): Future
    {
        $this->recorder->add('async:' . $this->name);
        $deferred = new Deferred();
        $deferred->resolve(null);

        return $deferred->getFuture();
    }
}

final class ThrowingDisposable implements DisposableInterface
{
    public function __construct(private readonly string $message)
    {
    }

    public function dispose(): void
    {
        throw new \RuntimeException($this->message);
    }
}

final class ThrowingAsyncDisposable implements AsyncDisposableInterface
{
    public function __construct(private readonly string $message)
    {
    }

    public function disposeAsync(): Future
    {
        $deferred = new Deferred();
        $deferred->reject(new \RuntimeException($this->message));

        return $deferred->getFuture();
    }
}
