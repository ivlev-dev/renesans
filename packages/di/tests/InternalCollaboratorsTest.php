<?php

declare(strict_types=1);

namespace Renesans\DI\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';
require_once __DIR__ . '/ContainerTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\DI\Container;
use Renesans\DI\Exception\NotFoundException;
use Renesans\DI\Internal\ReflectionPlanner;
use Renesans\DI\Tests\Fixtures\Logger;
use Renesans\DI\Tests\Fixtures\LoggerInterface;
use Renesans\DI\Tests\Fixtures\ServiceWithDeps;

final class InternalCollaboratorsTest extends ContainerTestCase
{
    #[Test]
    public function itCachesClassAndCallablePlans(): void
    {
        $planner = new ReflectionPlanner();
        $first = $planner->classPlan(ServiceWithDeps::class);
        $second = $planner->classPlan(ServiceWithDeps::class);
        self::assertSame($first, $second);

        $closure = static fn (int $value = 3): int => $value * 2;
        self::assertSame($planner->closurePlan($closure), $planner->closurePlan($closure));
        self::assertSame([], $planner->constructorPlan($planner->metadataFor(Logger::class)));

        $container = new Container();
        $container->value(LoggerInterface::class, new Logger());
        $container->singleton('collaborator.service', ServiceWithDeps::class);
        $service = $container->get('collaborator.service');
        self::assertSame($service, $container->get('collaborator.service'));
    }

    #[Test]
    public function itCachesNegativeReflectionResultsForMissingAndNonInstantiableClasses(): void
    {
        $planner = new ReflectionPlanner();
        $missing = 'Renesans\\DI\\Tests\\Fixtures\\DefinitelyMissingClass';

        for ($i = 0; $i < 2; $i++) {
            try {
                $planner->lookupMetadata($missing);
                self::fail('Expected missing class NotFoundException');
            } catch (NotFoundException $error) {
                self::assertStringContainsString($missing, $error->getMessage());
            }
        }

        for ($i = 0; $i < 2; $i++) {
            try {
                $planner->metadataFor(LoggerInterface::class);
                self::fail('Expected non-instantiable NotFoundException');
            } catch (NotFoundException $error) {
                self::assertStringContainsString('not instantiable', $error->getMessage());
            }
        }
    }

    #[Test]
    public function itDelegatesFactoriesAndScopedDisposalThroughCollaborators(): void
    {
        $container = new Container();
        $calls = 0;
        $container->factory(
            'factory.value',
            static function (int $seed = 21) use (&$calls): int {
                $calls++;

                return $seed * 2;
            },
            \Renesans\DI\Lifetime::Transient,
        );

        $first = $container->get('factory.value');
        $second = $container->get('factory.value');
        self::assertSame(42, $first);
        self::assertSame(42, $second);
        self::assertSame(2, $calls);

        $recorder = new \Renesans\DI\Tests\Fixtures\DisposalRecorder();
        $container->value('recorder', $recorder);
        $container->scoped(
            'scoped.sync',
            static fn (): \Renesans\DI\Tests\Fixtures\SyncDisposable => new \Renesans\DI\Tests\Fixtures\SyncDisposable($recorder, 'outer'),
        );

        $result = $container->withScope(static function () use ($container, $recorder): array {
            $inner = $container->get('scoped.sync');
            $eventsDuring = $recorder->events;

            return [$inner, $eventsDuring];
        });

        self::assertInstanceOf(\Renesans\DI\Tests\Fixtures\SyncDisposable::class, $result[0]);
        self::assertSame([], $result[1]);
        self::assertSame(['dispose:outer'], $recorder->events);
    }
}
