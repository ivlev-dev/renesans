<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\Seeder\SeederInterface;
use Renesans\Migrations\Seeder\SeederRegistry;
use Renesans\Migrations\Seeder\SeederRunner;
use Renesans\Migrations\Tests\Fixtures\AlphaSeeder;
use Renesans\Migrations\Tests\Fixtures\BetaSeeder;
use Renesans\Migrations\Tests\Fixtures\ChildSeeder;
use Renesans\Migrations\Tests\Fixtures\CycleASeeder;
use Renesans\Migrations\Tests\Fixtures\DirectSeeder;
use Renesans\Migrations\Tests\Fixtures\DuplicateCallSeeder;
use Renesans\Migrations\Tests\Fixtures\GammaSeeder;
use Renesans\Migrations\Tests\Fixtures\MissingDependencySeeder;
use Renesans\Migrations\Tests\Fixtures\NotASeeder;
use Renesans\Migrations\Tests\Fixtures\SeederTrace;

final class SeederTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SeederTrace::reset();
    }

    protected function tearDown(): void
    {
        SeederTrace::reset();
        parent::tearDown();
    }

    #[Test]
    public function itRunsSeedersInDependencyOrderWithLogsAndNestedCalls(): void
    {
        $registry = new SeederRegistry();
        $registry->add(AlphaSeeder::class);
        $registry->add(GammaSeeder::class);
        $runner = new SeederRunner($registry);
        self::assertSame($registry, $runner->getRegistry());
        self::assertSame([AlphaSeeder::class, GammaSeeder::class], $registry->all());
        self::assertTrue($registry->has(AlphaSeeder::class));
        self::assertFalse($registry->has(ChildSeeder::class));

        $logs = [];
        $executed = $runner->run(null, static function (string $message) use (&$logs): void {
            $logs[] = $message;
        });

        self::assertSame([BetaSeeder::class, AlphaSeeder::class, ChildSeeder::class, GammaSeeder::class], $executed);
        self::assertSame(['beta', 'alpha', 'gamma', 'child', 'gamma-end'], SeederTrace::$events);
        self::assertContains('Seeding: ' . BetaSeeder::class, $logs);
        self::assertContains('Seeded: ' . BetaSeeder::class, $logs);
        self::assertContains('gamma-log', $logs);
        self::assertSame(
            ['Seeding: ' . BetaSeeder::class, 'Seeded: ' . BetaSeeder::class],
            array_slice($logs, 0, 2),
        );
    }

    #[Test]
    public function itSkipsSeedersThatWereAlreadyExecutedInTheSameRun(): void
    {
        $registry = new SeederRegistry();
        $registry->add(DuplicateCallSeeder::class);
        $runner = new SeederRunner($registry);

        $executed = $runner->run([ChildSeeder::class, DuplicateCallSeeder::class]);

        self::assertSame([ChildSeeder::class, DuplicateCallSeeder::class], $executed);
        self::assertSame(['child', 'duplicate', 'duplicate-end'], SeederTrace::$events);
    }

    #[Test]
    public function itRunsExplicitClassListAndSupportsDirectInterfaceImplementation(): void
    {
        $registry = new SeederRegistry();
        $registry->add(DirectSeeder::class);
        $runner = new SeederRunner($registry);

        $executed = $runner->run([DirectSeeder::class]);

        self::assertSame([DirectSeeder::class], $executed);
        self::assertSame(['direct'], SeederTrace::$events);
    }

    #[Test]
    public function itRejectsCircularDependencies(): void
    {
        $registry = new SeederRegistry();
        $registry->add(CycleASeeder::class);

        $runner = new SeederRunner($registry);

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('Circular seeder dependency');
        $runner->run();
    }

    #[Test]
    public function itRejectsMissingDependencyAndInvalidRegistration(): void
    {
        $registry = new SeederRegistry();
        $registry->add(MissingDependencySeeder::class);
        $runner = new SeederRunner($registry);

        try {
            $runner->run();
            self::fail('Expected missing dependency failure');
        } catch (MigrationException $error) {
            self::assertStringContainsString('No\\Such\\Seeder', $error->getMessage());
        }

        try {
            $registry->add(NotASeeder::class);
            self::fail('Expected invalid seeder class failure');
        } catch (MigrationException $error) {
            self::assertStringContainsString(SeederInterface::class, $error->getMessage());
        }

        try {
            $registry->add('');
            self::fail('Expected empty seeder class failure');
        } catch (MigrationException $error) {
            self::assertStringContainsString('empty', strtolower($error->getMessage()));
        }
    }

    #[Test]
    public function itSupportsInstancesCustomResolverAndDirectCalls(): void
    {
        $instance = new class () extends \Renesans\Migrations\Seeder\Seeder {
            public function run(): void
            {
                SeederTrace::add('resolved');
                $this->call(BetaSeeder::class);
            }
        };
        $instanceClass = $instance::class;
        $resolverCalled = false;
        $registry = new SeederRegistry(static function (string $class) use ($instance, &$resolverCalled): SeederInterface {
            $resolverCalled = true;

            return $class === $instance::class ? $instance : new BetaSeeder();
        });
        $registry->add($instanceClass);
        $runner = new SeederRunner($registry);

        $executed = $runner->run();

        self::assertTrue($resolverCalled);
        self::assertSame([BetaSeeder::class, $instanceClass], $executed);
        self::assertSame(['resolved', 'beta'], SeederTrace::$events);
    }

    #[Test]
    public function itRejectsUnknownSeederAndEmptyResolverResult(): void
    {
        $registry = new SeederRegistry();
        self::assertFalse($registry->has(''));

        try {
            $registry->resolve('No\\Such\\Seeder');
            self::fail('Expected unknown seeder failure');
        } catch (MigrationException $error) {
            self::assertStringContainsString('not registered', $error->getMessage());
        }

        $registry->add(BetaSeeder::class);
        try {
            $registry->resolve('');
            self::fail('Expected empty seeder failure');
        } catch (MigrationException $error) {
            self::assertStringContainsString('empty', strtolower($error->getMessage()));
        }

        $badRegistry = new SeederRegistry(static fn (string $class): mixed => \stdClass::class);
        $badRegistry->add(BetaSeeder::class);
        try {
            $badRegistry->resolve(BetaSeeder::class);
            self::fail('Expected invalid resolver result failure');
        } catch (MigrationException $error) {
            self::assertStringContainsString(SeederInterface::class, $error->getMessage());
        }
    }

    #[Test]
    public function itRejectsCallingSeederWithoutRunner(): void
    {
        $seeder = new class () extends \Renesans\Migrations\Seeder\Seeder {
            public function run(): void
            {
                $this->call(ChildSeeder::class);
            }
        };

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('not attached');
        $seeder->run();
    }
}
