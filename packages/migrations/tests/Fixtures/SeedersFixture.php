<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;
use Renesans\Migrations\Seeder\Seeder;
use Renesans\Migrations\Seeder\SeederInterface;

final class SeederTrace
{
    /** @var list<string> */
    public static array $events = [];

    public static function reset(): void
    {
        self::$events = [];
    }

    public static function add(string $event): void
    {
        self::$events[] = $event;
    }
}

final class SeederDependency
{
    public function __construct(
        public readonly string $value = 'default',
    ) {
    }
}

class BetaSeeder extends Seeder
{
    public function run(): void
    {
        SeederTrace::add('beta');
    }
}

class AlphaSeeder extends Seeder
{
    public function dependencies(): array
    {
        return [BetaSeeder::class];
    }

    public function run(): void
    {
        SeederTrace::add('alpha');
    }
}

class ChildSeeder extends Seeder
{
    public function run(): void
    {
        SeederTrace::add('child');
    }
}

class GammaSeeder extends Seeder
{
    public function run(): void
    {
        SeederTrace::add('gamma');
        $this->call(ChildSeeder::class);
        $this->log('gamma-log');
        SeederTrace::add('gamma-end');
    }
}

class DuplicateCallSeeder extends Seeder
{
    public function run(): void
    {
        SeederTrace::add('duplicate');
        $this->call(ChildSeeder::class);
        SeederTrace::add('duplicate-end');
    }
}

class CycleASeeder extends Seeder
{
    public function dependencies(): array
    {
        return [CycleBSeeder::class];
    }

    public function run(): void
    {
        SeederTrace::add('cycle-a');
    }
}

class CycleBSeeder extends Seeder
{
    public function dependencies(): array
    {
        return [CycleASeeder::class];
    }

    public function run(): void
    {
        SeederTrace::add('cycle-b');
    }
}

class MissingDependencySeeder extends Seeder
{
    public function dependencies(): array
    {
        /** @phpstan-ignore return.type (fixture intentionally returns a non-existent seeder class) */
        return ['No\\Such\\Seeder'];
    }

    public function run(): void
    {
        SeederTrace::add('missing-dependency');
    }
}

class InjectedSeeder extends Seeder
{
    public function __construct(
        private readonly SeederDependency $dependency,
    ) {
    }

    public function run(): void
    {
        SeederTrace::add('injected:' . $this->dependency->value);
    }
}

final class DirectSeeder implements SeederInterface
{
    public function run(): void
    {
        SeederTrace::add('direct');
    }
}

final class NotASeeder
{
}

final class SchemaStubConnection implements ConnectionInterface
{
    /** @var list<array{sql: string, params: array<int|string, mixed>}> */
    public array $executed = [];

    /** @var list<array{sql: string, params: array<int|string, mixed>}> */
    public array $queried = [];

    /**
     * @param array<string, list<array<string, mixed>>> $queryResults
     */
    public function __construct(
        private readonly string $driver,
        private readonly array $queryResults = [],
    ) {
    }

    public function query(string $sql, array $params = []): Result
    {
        $this->queried[] = ['sql' => $sql, 'params' => $params];

        foreach ($this->queryResults as $needle => $rows) {
            if (str_contains($sql, $needle)) {
                return new Result($rows);
            }
        }

        return new Result([]);
    }

    public function execute(string $sql, array $params = []): Result
    {
        $this->executed[] = ['sql' => $sql, 'params' => $params];

        return new Result([]);
    }

    public function transaction(callable $callback): mixed
    {
        return $callback($this);
    }

    public function beginTransaction(): void
    {
    }

    public function commit(): void
    {
    }

    public function rollBack(): void
    {
    }

    public function inTransaction(): bool
    {
        return false;
    }

    public function lastInsertId(): ?string
    {
        return null;
    }

    public function isClosed(): bool
    {
        return false;
    }

    public function close(): void
    {
    }

    public function getDriverName(): string
    {
        return $this->driver;
    }
}
