<?php

declare(strict_types=1);

namespace Renesans\Testing\Factory;

use Closure;
use ReflectionClass;
use Renesans\Orm\EntityManager;
use Throwable;

/**
 * Registry mapping entity classes to their factories.
 */
final class FactoryRegistry
{
    /**
     * @var array<string, array{
     *     class: string,
     *     factory: Factory<object>|Closure(): mixed|class-string<Factory<object>>
     * }>
     */
    private array $factories = [];

    public function __construct(
        private readonly ?EntityManager $entityManager = null,
        private readonly ?Fake $fake = null,
    ) {
    }

    /**
     * @param Factory<object>|Closure(): mixed|class-string<Factory<object>> $factory
     */
    public function register(string $entityClass, Factory|Closure|string $factory): self
    {
        $class = ltrim(trim($entityClass), '\\');

        if ($class === '') {
            throw new FactoryException('Entity class name must not be empty');
        }

        if (!class_exists($class)) {
            throw new FactoryException(sprintf("Entity class '%s' not found", $class));
        }

        if (is_string($factory)) {
            $normalized = ltrim(trim($factory), '\\');

            if ($normalized === '' || !class_exists($normalized) || !is_subclass_of($normalized, Factory::class)) {
                throw new FactoryException(sprintf("Factory class '%s' must extend %s", $factory, Factory::class));
            }

            /** @var class-string<Factory<object>> $normalized */
            $factory = $normalized;
        }

        $this->factories[strtolower($class)] = ['class' => $class, 'factory' => $factory];

        return $this;
    }

    public function has(string $entityClass): bool
    {
        return isset($this->factories[strtolower(ltrim(trim($entityClass), '\\'))]);
    }

    public function forget(string $entityClass): void
    {
        unset($this->factories[strtolower(ltrim(trim($entityClass), '\\'))]);
    }

    /**
     * @return list<string>
     */
    public function entityClasses(): array
    {
        $classes = [];

        foreach ($this->factories as $entry) {
            $classes[] = $entry['class'];
        }

        return $classes;
    }

    /**
     * @return Factory<object>
     */
    public function for(string $entityClass): Factory
    {
        $class = ltrim(trim($entityClass), '\\');
        $entry = $this->factories[strtolower($class)] ?? null;

        if ($entry === null) {
            throw new FactoryException(sprintf("Factory for entity '%s' is not registered", $class));
        }

        $factory = $entry['factory'];

        if ($factory instanceof Factory) {
            return $factory;
        }

        if (is_string($factory)) {
            try {
                $reflection = new ReflectionClass($factory);
                $instance = $reflection->getConstructor() === null
                    ? $reflection->newInstance()
                    : $reflection->newInstance($this->entityManager, $this->fake);
            } catch (Throwable $error) {
                throw new FactoryException(
                    sprintf("Unable to instantiate factory '%s': %s", $factory, $error->getMessage()),
                );
            }

            return $instance;
        }

        $instance = $factory();

        if (!$instance instanceof Factory) {
            throw new FactoryException(
                sprintf("Factory resolver for entity '%s' must return %s", $class, Factory::class),
            );
        }

        return $instance;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return object|array<array-key, mixed>
     */
    public function make(string $entityClass, array $attributes = []): object|array
    {
        return $this->for($entityClass)->make($attributes);
    }

    /**
     * @param array<string, mixed> $attributes
     * @return object|array<array-key, mixed>
     */
    public function create(string $entityClass, array $attributes = []): object|array
    {
        return $this->for($entityClass)->create($attributes);
    }
}
