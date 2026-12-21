<?php

declare(strict_types=1);

namespace Renesans\Migrations\Seeder;

use Closure;
use Renesans\Migrations\Exception\MigrationException;
use ReflectionClass;
use Throwable;

final class SeederRegistry
{
    /** @var array<string, class-string<SeederInterface>|SeederInterface> */
    private array $seeders = [];

    /** @var (Closure(string): mixed)|null */
    private readonly ?Closure $resolver;

    /**
     * @param (callable(string): mixed)|null $resolver
     */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver === null ? null : Closure::fromCallable($resolver);
    }

    /**
     * @param string|SeederInterface $seeder Class name or instance.
     */
    public function add(string|SeederInterface $seeder): void
    {
        if ($seeder instanceof SeederInterface) {
            $class = $seeder::class;
            $this->seeders[strtolower($class)] = $seeder;

            return;
        }

        $class = self::validateClassName($seeder);
        $this->seeders[strtolower($class)] = $class;
    }

    public function has(string $class): bool
    {
        $normalized = ltrim(trim($class), '\\');

        return $normalized !== '' && isset($this->seeders[strtolower($normalized)]);
    }

    /**
     * @return list<class-string<SeederInterface>>
     */
    public function all(): array
    {
        $classes = [];

        foreach ($this->seeders as $seeder) {
            /** @var class-string<SeederInterface> $class */
            $class = is_string($seeder) ? $seeder : $seeder::class;
            $classes[] = $class;
        }

        return $classes;
    }

    public function resolve(string $class): SeederInterface
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '') {
            throw new MigrationException('Seeder class name must not be empty');
        }

        $key = strtolower($normalized);
        $entry = $this->seeders[$key] ?? null;

        if ($entry === null) {
            throw new MigrationException(sprintf("Seeder '%s' is not registered", $normalized));
        }

        if ($entry instanceof SeederInterface) {
            return $entry;
        }

        if ($this->resolver !== null) {
            $instance = ($this->resolver)($entry);

            if (!$instance instanceof SeederInterface) {
                throw new MigrationException(
                    sprintf("Resolver for seeder '%s' must return %s", $entry, SeederInterface::class),
                );
            }

            return $instance;
        }

        try {
            $reflection = new ReflectionClass($entry);
            $instance = $reflection->newInstance();
        } catch (Throwable $error) {
            throw new MigrationException(
                sprintf("Failed to instantiate seeder '%s': %s", $entry, $error->getMessage()),
                0,
                $error,
            );
        }

        return $instance;
    }

    /**
     * @return class-string<SeederInterface>
     */
    private static function validateClassName(string $class): string
    {
        $normalized = ltrim(trim($class), '\\');

        if ($normalized === '') {
            throw new MigrationException('Seeder class name must not be empty');
        }

        if (!class_exists($normalized)) {
            throw new MigrationException(sprintf("Seeder class '%s' not found", $normalized));
        }

        if (!is_subclass_of($normalized, SeederInterface::class)) {
            throw new MigrationException(
                sprintf("Seeder '%s' must implement %s", $normalized, SeederInterface::class),
            );
        }

        /** @var class-string<SeederInterface> $normalized */
        return $normalized;
    }
}
