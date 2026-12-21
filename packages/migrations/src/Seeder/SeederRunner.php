<?php

declare(strict_types=1);

namespace Renesans\Migrations\Seeder;

use Closure;
use Renesans\Migrations\Exception\MigrationException;

final class SeederRunner
{
    /** @var array<string, SeederInterface> */
    private array $instances = [];

    /** @var array<string, true> */
    private array $executed = [];

    /** @var array<string, true> */
    private array $visiting = [];

    /** @var list<class-string<SeederInterface>> */
    private array $order = [];

    /** @var (Closure(string): void)|null */
    private ?Closure $logger = null;

    private bool $running = false;

    public function __construct(
        private readonly SeederRegistry $registry,
    ) {
    }

    public function getRegistry(): SeederRegistry
    {
        return $this->registry;
    }

    /**
     * Runs the requested seeders and their dependencies in dependency order.
     *
     * @param list<string>|null $classes
     * @param (callable(string): void)|null $logger
     * @return list<class-string<SeederInterface>> Executed seeder classes in order.
     */
    public function run(?array $classes = null, ?callable $logger = null): array
    {
        $this->instances = [];
        $this->executed = [];
        $this->visiting = [];
        $this->order = [];
        $this->logger = $logger === null ? null : Closure::fromCallable($logger);
        $this->running = true;
        $roots = $classes ?? $this->registry->all();

        try {
            foreach ($roots as $class) {
                if (trim($class) === '') {
                    throw new MigrationException('Seeder class names must be non-empty strings');
                }

                $this->visit($class);
            }
        } finally {
            $this->running = false;
            $this->logger = null;
        }

        return $this->order;
    }

    /**
     * Runs seeders from within an active run, skipping seeders already executed.
     *
     * @param string|list<string> $seeders
     */
    public function call(string|array $seeders): void
    {
        $list = is_string($seeders) ? [$seeders] : $seeders;

        foreach ($list as $class) {
            if (trim($class) === '') {
                throw new MigrationException('Seeder class names must be non-empty strings');
            }
        }

        if (!$this->running) {
            $this->run($list);

            return;
        }

        foreach ($list as $class) {
            $this->visit($class);
        }
    }

    private function visit(string $requestedClass): void
    {
        $instance = $this->resolveInstance($requestedClass);
        $class = $instance::class;

        if (isset($this->executed[$class])) {
            return;
        }

        if (isset($this->visiting[$class])) {
            $chain = array_keys($this->visiting);
            $chain[] = $class;

            throw new MigrationException(
                'Circular seeder dependency detected: ' . implode(' -> ', $chain),
            );
        }

        $this->visiting[$class] = true;

        try {
            $dependencies = $instance instanceof Seeder ? $instance->dependencies() : [];

            foreach ($dependencies as $dependency) {
                if (trim($dependency) === '') {
                    throw new MigrationException(
                        sprintf("Seeder '%s' has an invalid dependency", $class),
                    );
                }

                $this->visit($dependency);
            }

            if ($instance instanceof Seeder) {
                $instance->attachRunner($this, function (string $message): void {
                    $this->writeLog($message);
                });
            }

            $this->writeLog('Seeding: ' . $class);
            $instance->run();
            $this->executed[$class] = true;
            $this->order[] = $class;
            $this->writeLog('Seeded: ' . $class);
        } finally {
            unset($this->visiting[$class]);
        }
    }

    private function resolveInstance(string $class): SeederInterface
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '') {
            throw new MigrationException('Seeder class name must not be empty');
        }

        if (isset($this->instances[$normalized])) {
            return $this->instances[$normalized];
        }

        if (!$this->registry->has($normalized)) {
            $this->registry->add($normalized);
        }

        $instance = $this->registry->resolve($normalized);
        $this->instances[$instance::class] = $instance;
        $this->instances[$normalized] = $instance;

        return $instance;
    }

    private function writeLog(string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($message);
        }
    }
}
