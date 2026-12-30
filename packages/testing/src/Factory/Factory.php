<?php

declare(strict_types=1);

namespace Renesans\Testing\Factory;

use Closure;
use DateTimeInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionParameter;
use Renesans\Orm\Collection\ArrayCollection;
use Renesans\Orm\Collection\Collection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Internal\ReflectionHelper;
use Renesans\Orm\Metadata\ClassMetadata;
use Renesans\Orm\Metadata\MetadataFactory;
use Renesans\Orm\Metadata\PropertyMetadata;
use Throwable;

/**
 * Base factory for ORM entities with fake attributes, states, sequences and
 * optional automatic persistence through EntityManager.
 *
 * @template T of object
 */
abstract class Factory
{
    private readonly MetadataFactory $metadataFactory;

    private readonly Fake $fake;

    private ?int $count = null;

    /** @var list<mixed> */
    private array $states = [];

    /** @var list<mixed>|null */
    private ?array $sequence = null;

    private int $sequenceCursor = 0;

    public function __construct(
        private readonly ?EntityManager $entityManager = null,
        ?Fake $fake = null,
    ) {
        $this->metadataFactory = $entityManager?->getMetadataFactory() ?? new MetadataFactory();
        $this->fake = $fake ?? new Fake();
    }

    /**
     * @return class-string<T>
     */
    abstract protected function entityClass(): string;

    /**
     * Base attributes for every generated entity. Missing mapped columns are
     * filled with fake values automatically.
     *
     * @return array<string, mixed>
     */
    protected function definition(): array
    {
        return [];
    }

    protected function fake(): Fake
    {
        return $this->fake;
    }

    protected function metadata(): ClassMetadata
    {
        return $this->metadataFactory->getMetadata($this->entityClass());
    }

    protected function entityManager(): EntityManager
    {
        if ($this->entityManager === null) {
            throw new FactoryException(
                sprintf("Factory for '%s' requires an EntityManager for persistence", $this->entityClass()),
            );
        }

        return $this->entityManager;
    }

    /**
     * Generates one entity, or a list when count()/times() is configured.
     *
     * @param array<string, mixed> $attributes
     * @return T|list<T>
     */
    public function make(array $attributes = []): object|array
    {
        $entities = $this->generateEntities($attributes, false);

        if ($this->count === null) {
            return $entities[0];
        }

        return $entities;
    }

    /**
     * Generates and persists one entity, or a list when count()/times() is configured.
     *
     * @param array<string, mixed> $attributes
     * @return T|list<T>
     */
    public function create(array $attributes = []): object|array
    {
        $entities = $this->generateEntities($attributes, true);

        if ($entities !== []) {
            $entityManager = $this->entityManager();

            foreach ($entities as $entity) {
                $entityManager->persist($entity);
            }

            $entityManager->flush();
        }

        if ($this->count === null) {
            return $entities[0];
        }

        return $entities;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return list<T>
     */
    public function createMany(int $count, array $attributes = []): array
    {
        $result = $this->count($count)->create($attributes);

        if (!is_array($result)) {
            throw new FactoryException('Factory createMany must return a list of entities');
        }

        /** @var list<T> $result */
        return $result;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return list<T>
     */
    public function makeMany(int $count, array $attributes = []): array
    {
        $result = $this->count($count)->make($attributes);

        if (!is_array($result)) {
            throw new FactoryException('Factory makeMany must return a list of entities');
        }

        /** @var list<T> $result */
        return $result;
    }

    public function count(int $count): static
    {
        if ($count < 0) {
            throw new FactoryException('Factory count must not be negative');
        }

        $clone = clone $this;
        $clone->count = $count;

        return $clone;
    }

    public function times(int $times): static
    {
        return $this->count($times);
    }

    /**
     * @param array<string, mixed>|callable(array<string, mixed>): array<string, mixed> $state
     */
    public function state(array|callable $state): static
    {
        $clone = clone $this;
        $clone->states[] = $state;

        return $clone;
    }

    /**
     * Cycles through the given attribute sets/transformations for generated entities.
     *
     * @param array<array-key, mixed> $sequence
     */
    public function sequence(array $sequence): static
    {
        $entries = [];

        foreach ($sequence as $entry) {
            if (!is_array($entry) && !is_callable($entry)) {
                throw new FactoryException('Factory sequence entries must be arrays or callables');
            }

            $entries[] = $entry;
        }

        if ($entries === []) {
            throw new FactoryException('Factory sequence must not be empty');
        }

        $clone = clone $this;
        $clone->sequence = $entries;
        $clone->sequenceCursor = 0;

        return $clone;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return list<T>
     */
    private function generateEntities(array $attributes, bool $persist): array
    {
        $overrides = $this->normalizeAttributes($attributes);
        $total = $this->count ?? 1;
        $startIndex = $this->sequenceCursor;
        $this->sequenceCursor += $total;
        $metadata = $this->metadata();
        $entities = [];

        for ($i = 0; $i < $total; $i++) {
            $resolved = $this->resolveAttributes($metadata, $startIndex + $i, $overrides);
            $entity = $this->makeEntity($metadata, $resolved, $persist);
            $this->resolveAssociations($entity, $metadata, $persist);
            $entities[] = $entity;
        }

        return $entities;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function resolveAttributes(ClassMetadata $metadata, int $index, array $overrides): array
    {
        $attributes = $this->normalizeAttributes($this->definition());

        if ($this->sequence !== null) {
            $entry = $this->sequence[$index % count($this->sequence)];
            $attributes = array_replace(
                $attributes,
                $this->normalizeAttributes($this->evaluateTransformation($entry, $attributes)),
            );
        }

        foreach ($this->states as $state) {
            $attributes = array_replace(
                $attributes,
                $this->normalizeAttributes($this->evaluateTransformation($state, $attributes)),
            );
        }

        foreach ($metadata->properties as $property) {
            if ($property->generated && $property->primary) {
                continue;
            }

            if (array_key_exists($property->propertyName, $attributes)) {
                continue;
            }

            $attributes[$property->propertyName] = $this->fakeValueForProperty($metadata, $property, $index);
        }

        return array_replace($attributes, $overrides);
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function evaluateTransformation(mixed $transformation, array $attributes): array
    {
        if (is_array($transformation)) {
            return $transformation;
        }

        if (!is_callable($transformation)) {
            throw new FactoryException('Factory state must be an array or callable');
        }

        $result = $transformation($attributes);

        if (!is_array($result)) {
            throw new FactoryException('Factory state callable must return an array of attributes');
        }

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * @param array<array-key, mixed> $attributes
     * @return array<string, mixed>
     */
    private function normalizeAttributes(array $attributes): array
    {
        $metadata = $this->metadata();
        $normalized = [];

        foreach ($attributes as $key => $value) {
            if (!is_string($key) || trim($key) === '') {
                throw new FactoryException('Factory attribute names must be non-empty strings');
            }

            $propertyName = $key;

            if (!array_key_exists($propertyName, $metadata->properties) && !array_key_exists($propertyName, $metadata->associations)) {
                $byColumn = $metadata->getPropertyNameByColumn($key);

                if ($byColumn === null) {
                    throw new FactoryException(
                        sprintf("Unknown attribute '%s' for entity '%s'", $key, $metadata->className),
                    );
                }

                $propertyName = $byColumn;
            }

            $association = $metadata->associations[$propertyName] ?? null;

            if ($association !== null && $association->isToMany() && !$value instanceof Collection && $value !== null) {
                if (is_iterable($value)) {
                    $items = [];

                    foreach ($value as $item) {
                        $items[] = $item;
                    }

                    $value = new ArrayCollection($items);
                } else {
                    $value = new ArrayCollection([$value]);
                }
            }

            $normalized[$propertyName] = $value;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return T
     */
    private function makeEntity(ClassMetadata $metadata, array $attributes, bool $persist): object
    {
        $entity = $this->instantiate($attributes);

        foreach ($metadata->associations as $association) {
            if (!$association->isToMany()) {
                continue;
            }

            $current = ReflectionHelper::read($entity, $association->propertyName, null);

            if (!$current instanceof Collection) {
                ReflectionHelper::write($entity, $association->propertyName, new ArrayCollection());
            }
        }

        foreach ($attributes as $name => $value) {
            $association = $metadata->associations[$name] ?? null;

            if ($association !== null && $association->isToMany()) {
                if ($value === null) {
                    $value = new ArrayCollection();
                } elseif (!$value instanceof Collection && !is_iterable($value)) {
                    $value = new ArrayCollection([$value]);
                }
            } elseif ($association !== null && $association->isToOne() && $this->isAssociationResolver($value)) {
                $resolved = $this->resolveAssociationValue($value, $persist, $name);

                if ($resolved !== null) {
                    $this->ensureAssociationManaged($resolved, $persist);
                }

                $value = $resolved;
            }

            ReflectionHelper::write($entity, $name, $value);
        }

        $this->initializeUnmappedProperties($entity, $metadata);

        return $entity;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return T
     */
    private function instantiate(array $attributes): object
    {
        $class = $this->entityClass();

        try {
            $reflection = new ReflectionClass($class);
            $constructor = $reflection->getConstructor();

            if ($constructor === null) {
                return $reflection->newInstance();
            }

            $args = [];
            $required = $constructor->getNumberOfRequiredParameters();

            if ($required === 0) {
                foreach ($constructor->getParameters() as $parameter) {
                    $value = $this->constructorValue($parameter, $attributes, true);

                    if ($value['found']) {
                        $args[] = $value['value'];
                    } elseif ($parameter->isDefaultValueAvailable()) {
                        $args[] = $parameter->getDefaultValue();
                    }
                }

                return $args === [] ? $reflection->newInstance() : $reflection->newInstanceArgs($args);
            }

            foreach ($constructor->getParameters() as $parameter) {
                if ($parameter->isVariadic()) {
                    break;
                }

                $value = $this->constructorValue($parameter, $attributes, false);

                if ($value['found']) {
                    $args[] = $value['value'];
                    continue;
                }

                if ($parameter->isDefaultValueAvailable()) {
                    $args[] = $parameter->getDefaultValue();
                    continue;
                }

                if ($parameter->allowsNull()) {
                    $args[] = null;
                    continue;
                }

                throw new FactoryException(sprintf(
                    "Constructor parameter '%s' of entity '%s' requires an attribute value",
                    $parameter->getName(),
                    $class,
                ));
            }

            return $reflection->newInstanceArgs($args);
        } catch (FactoryException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new FactoryException(
                sprintf("Unable to instantiate entity '%s': %s", $class, $error->getMessage()),
            );
        }
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array{found: bool, value: mixed}
     */
    private function constructorValue(ReflectionParameter $parameter, array $attributes, bool $optional): array
    {
        $name = $parameter->getName();

        if (array_key_exists($name, $attributes)) {
            return ['found' => true, 'value' => $attributes[$name]];
        }

        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));

        if ($snake !== $name && array_key_exists($snake, $attributes)) {
            return ['found' => true, 'value' => $attributes[$snake]];
        }

        $camel = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $name))));

        if ($camel !== $name && array_key_exists($camel, $attributes)) {
            return ['found' => true, 'value' => $attributes[$camel]];
        }

        if ($optional) {
            return ['found' => false, 'value' => null];
        }

        return ['found' => false, 'value' => null];
    }

    private function initializeUnmappedProperties(object $entity, ClassMetadata $metadata): void
    {
        $mapped = [];

        foreach ($metadata->properties as $property) {
            $mapped[$property->propertyName] = true;
        }

        foreach ($metadata->associations as $association) {
            $mapped[$association->propertyName] = true;
        }

        $reflection = new ReflectionClass($entity);
        $class = $reflection;

        while ($class !== false) {
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }

                if (isset($mapped[$property->getName()]) || $property->isInitialized($entity)) {
                    continue;
                }

                $type = $property->getType();

                if ($type instanceof ReflectionNamedType) {
                    if ($type->allowsNull()) {
                        $value = null;
                    } elseif ($type->isBuiltin()) {
                        $value = match ($type->getName()) {
                            'string' => '',
                            'int' => 0,
                            'float' => 0.0,
                            'bool' => false,
                            'array' => [],
                            default => null,
                        };
                    } elseif (is_a($type->getName(), DateTimeInterface::class, true)) {
                        $value = new \DateTimeImmutable();
                    } else {
                        $value = null;
                    }

                    if ($value === null && !$type->allowsNull()) {
                        throw new FactoryException(sprintf(
                            "Entity '%s' has uninitialized property '%s' that cannot be populated automatically",
                            $entity::class,
                            $property->getName(),
                        ));
                    }
                } elseif ($type instanceof \ReflectionUnionType && $type->allowsNull()) {
                    $value = null;
                } else {
                    $value = null;
                }

                $property->setValue($entity, $value);
            }

            $class = $class->getParentClass();
        }
    }

    private function resolveAssociations(object $entity, ClassMetadata $metadata, bool $persist): void
    {
        foreach ($metadata->associations as $association) {
            $property = $association->propertyName;

            if ($association->isToOne()) {
                $value = ReflectionHelper::read($entity, $property, null);

                if ($value === null) {
                    continue;
                }

                if ($this->isAssociationResolver($value)) {
                    $resolved = $this->resolveAssociationValue($value, $persist, $property);
                    ReflectionHelper::write($entity, $property, $resolved);

                    if ($resolved !== null) {
                        $this->ensureAssociationManaged($resolved, $persist);
                    }
                } elseif (is_object($value)) {
                    $this->ensureAssociationManaged($value, $persist);
                }

                continue;
            }

            $value = ReflectionHelper::read($entity, $property, null);

            if (!$value instanceof Collection) {
                continue;
            }

            $items = $value->toArray();
            $changed = false;
            $resolvedItems = [];

            foreach ($items as $item) {
                if ($this->isAssociationResolver($item)) {
                    $resolved = $this->resolveAssociationValue($item, $persist, $property);

                    if ($resolved !== null) {
                        $resolvedItems[] = $resolved;
                    }

                    $changed = true;
                    continue;
                }

                if (!is_object($item)) {
                    throw new FactoryException(
                        sprintf("Association '%s' must contain entity objects or factories", $property),
                    );
                }

                $this->ensureAssociationManaged($item, $persist);
                $resolvedItems[] = $item;
            }

            if ($changed) {
                $collection = new ArrayCollection($resolvedItems);
                ReflectionHelper::write($entity, $property, $collection);
            }
        }
    }

    private function isAssociationResolver(mixed $value): bool
    {
        return $value instanceof Factory || $value instanceof Closure;
    }

    private function resolveAssociationValue(mixed $value, bool $persist, string $property): ?object
    {
        if ($value instanceof Factory) {
            $result = $persist ? $value->create() : $value->make();

            if (is_array($result)) {
                throw new FactoryException(
                    sprintf("Association '%s' factory returned multiple entities; use a single entity factory", $property),
                );
            }

            return $result;
        }

        if ($value instanceof Closure) {
            $result = $value();

            if ($result instanceof Factory || $result instanceof Closure) {
                return $this->resolveAssociationValue($result, $persist, $property);
            }

            if ($result === null) {
                return null;
            }

            if (!is_object($result)) {
                throw new FactoryException(
                    sprintf("Association '%s' callable must return an entity object or null", $property),
                );
            }

            return $result;
        }

        throw new FactoryException(sprintf("Unsupported association value for '%s'", $property));
    }

    private function ensureAssociationManaged(object $target, bool $persist): void
    {
        if (!$persist || $this->entityManager === null) {
            return;
        }

        if ($this->entityManager->contains($target)) {
            return;
        }

        $metadata = $this->entityManager->getClassMetadata($this->entityManager->getEntityClass($target));
        $identifierValues = $this->entityManager->getIdentifierValues($metadata, $target);
        $hasIdentifier = $identifierValues !== [] && !in_array(null, $identifierValues, true);

        if (!$hasIdentifier) {
            $this->entityManager->persist($target);
        }
    }

    private function fakeValueForProperty(ClassMetadata $metadata, PropertyMetadata $property, int $index): mixed
    {
        $reflection = $this->propertyReflection($metadata->className, $property->propertyName);
        $expectsDate = $reflection !== null && $this->expectsDateObject($reflection);

        return match ($property->type) {
            'int', 'bigint', 'smallint' => $property->primary
                ? $index + 1
                : $this->fake->int(1, 100000),
            'float' => $this->fake->float(0.0, 1000.0),
            'decimal' => $this->decimalValue($property),
            'bool' => $this->fake->bool(),
            'string' => $this->stringValue($property, $index),
            'text' => $this->limitString($this->fake->sentence(6), $property->length),
            'datetime' => $expectsDate
                ? $this->fake->dateTime()
                : $this->fake->dateTime()->format('Y-m-d H:i:s'),
            'date' => $expectsDate
                ? $this->fake->dateTime()->setTime(0, 0)
                : $this->fake->date(),
            'json' => [
                'key' => $this->fake->string(8),
                'value' => $this->fake->int(0, 100),
            ],
            'binary' => $this->fake->string(16),
            'uuid' => $this->fake->uuid(),
            default => $this->fake->string(10),
        };
    }

    private function stringValue(PropertyMetadata $property, int $index): string
    {
        $length = $property->length ?? 255;
        $name = strtolower($property->propertyName);

        if (str_contains($name, 'email')) {
            $email = $this->fake->email();

            if (strlen($email) <= $length) {
                return $email;
            }

            return $this->limitString($this->fake->string(min($length, 8)) . '@e.co', $length);
        }

        if (str_ends_with($name, 'name')) {
            $value = $this->fake->name();

            if (strlen($value) <= $length) {
                return $value;
            }

            return $this->limitString($this->fake->string(min($length, 16)), $length);
        }

        if ($property->primary) {
            $prefix = 'key_' . ($index + 1) . '_';
            $remaining = max(0, min($length, 64) - strlen($prefix));
            $value = $prefix . ($remaining > 0 ? $this->fake->string($remaining) : '');

            return $this->limitString($value, $length);
        }

        $size = max(1, min($length, 16));

        return $this->limitString($this->fake->string($size), $length);
    }

    private function decimalValue(PropertyMetadata $property): string
    {
        $scale = max(0, $property->scale ?? 2);
        $precision = max($scale + 1, $property->precision ?? 10);
        $integerDigits = max(1, $precision - $scale);

        if ($scale === 0) {
            return (string) $this->fake->int(0, 999);
        }

        $integer = (string) $this->fake->int(0, (int) min(999999, 10 ** min($integerDigits, 6) - 1));
        $fraction = $this->fake->string($scale);
        $digits = (string) preg_replace('/\D/', '', $fraction);
        $digits = str_pad($digits, $scale, '0');

        return $integer . '.' . substr($digits, 0, $scale);
    }

    private function limitString(string $value, ?int $length): string
    {
        if ($length === null || $length <= 0) {
            return $value;
        }

        if (strlen($value) <= $length) {
            return $value;
        }

        return substr($value, 0, $length);
    }

    private function propertyReflection(string $className, string $propertyName): ?ReflectionProperty
    {
        $segments = explode('.', $propertyName);
        $currentClass = $className;
        $reflection = null;

        foreach ($segments as $segment) {
            $reflection = ReflectionHelper::getProperty($currentClass, $segment);

            if ($reflection === null) {
                return null;
            }

            $type = $reflection->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $currentClass = $type->getName();
            }
        }

        return $reflection;
    }

    private function expectsDateObject(ReflectionProperty $property): bool
    {
        $type = $property->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return false;
        }

        $name = $type->getName();

        return $name === DateTimeInterface::class
            || is_a($name, DateTimeInterface::class, true);
    }
}
