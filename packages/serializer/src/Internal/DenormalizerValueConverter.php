<?php

declare(strict_types=1);

namespace Renesans\Serializer\Internal;

use Closure;
use DateTimeInterface;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use Renesans\Serializer\Exception\MappingException;

/**
 * Converts raw decoded values into target PHP types described by a property plan.
 *
 * @internal
 */
final class DenormalizerValueConverter
{
    private readonly DenormalizerScalarConverter $scalars;

    private readonly DenormalizerEnumConverter $enums;

    private readonly DenormalizerDateTimeConverter $dates;

    /**
     * @param Closure(array<array-key, mixed>, string, bool, string): object $objectHydrator
     */
    public function __construct(
        private readonly DenormalizerTypeResolver $types,
        private readonly Closure $objectHydrator,
    ) {
        $this->scalars = new DenormalizerScalarConverter();
        $this->enums = new DenormalizerEnumConverter($this->scalars);
        $this->dates = new DenormalizerDateTimeConverter($this->types);
    }

    public function convert(mixed $value, DenormalizerProperty $plan, string $path, bool $xml): mixed
    {
        $kind = $plan->kind;

        if ($kind === 'int') {
            return is_int($value) ? $value : $this->scalars->convertInt($value, $path);
        }

        if ($kind === 'string') {
            return is_string($value) ? $value : $this->scalars->convertString($value, $path);
        }

        if ($kind === 'bool') {
            return is_bool($value) ? $value : $this->scalars->convertBool($value, $path);
        }

        if ($kind === 'float') {
            return is_float($value) && is_finite($value) ? $value : $this->scalars->convertFloat($value, $path);
        }

        if ($kind === 'mixed') {
            return $value;
        }

        if ($kind === 'array') {
            return $this->convertArray($value, $path, $xml, $plan->collectionClass);
        }

        if ($kind === 'enum') {
            return $this->enums->convert($value, $plan->typeName, $path);
        }

        if ($kind === 'date') {
            return $this->dates->convertPrepared($value, $plan->dateTarget, $path, $plan->dateFormat);
        }

        if ($kind === 'class') {
            $name = $plan->typeName;
            if ($value instanceof $name) {
                return $value;
            }
            if (is_array($value)) {
                return $this->hydrate($value, $name, $xml, $path);
            }
            if ($xml && is_scalar($value)) {
                return $this->hydrate(['#text' => $value], $name, true, $path);
            }
            throw new MappingException(sprintf(
                'Value at "%s" must be an array to map to %s, got %s',
                $path,
                $name,
                get_debug_type($value),
            ));
        }

        if ($kind === 'interface') {
            $name = $plan->typeName;
            if ($value instanceof $name) {
                return $value;
            }
            throw new MappingException(sprintf(
                'Value at "%s" must implement %s, got %s',
                $path,
                $name,
                get_debug_type($value),
            ));
        }

        if ($kind === 'true' || $kind === 'false') {
            return $this->scalars->convertLiteralBool($value, $kind === 'true', $path);
        }

        if ($kind === 'object') {
            return is_object($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be an object, got %s', $path, get_debug_type($value)));
        }

        if ($kind === 'iterable') {
            return is_iterable($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be iterable, got %s', $path, get_debug_type($value)));
        }

        if ($kind === 'callable') {
            return is_callable($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be callable', $path));
        }

        if ($kind === 'null') {
            throw new MappingException(sprintf('Value at "%s" must be null', $path));
        }

        if ($kind === 'union') {
            return $this->convertUnion($value, $plan->type, $path, $xml, $plan->collectionClass, $plan->reflection);
        }

        if ($kind === 'intersection') {
            if (!is_object($value)) {
                throw new MappingException(sprintf(
                    'Value at "%s" must be an object matching intersection type, got %s',
                    $path,
                    get_debug_type($value),
                ));
            }

            foreach ($plan->type->getTypes() as $candidate) {
                if (!is_a($value, $candidate->getName())) {
                    throw new MappingException(sprintf(
                        'Value at "%s" must implement %s',
                        $path,
                        $candidate->getName(),
                    ));
                }
            }

            return $value;
        }

        if ($kind === 'unsupported') {
            throw new MappingException(sprintf('Unsupported type "%s" at "%s"', $plan->typeName, $path));
        }

        if ($kind === 'invalid_parent') {
            throw new MappingException(sprintf('Property at "%s" has invalid parent type', $path));
        }

        return $value;
    }

    private function convertUnion(
        mixed $value,
        ReflectionUnionType $type,
        string $path,
        bool $xml,
        ?string $collectionClass,
        ?ReflectionProperty $property,
    ): mixed {
        $candidates = [];
        foreach ($type->getTypes() as $candidate) {
            if ($candidate instanceof ReflectionNamedType && $candidate->getName() === 'null') {
                continue;
            }
            $candidates[] = $candidate;
        }

        if ($candidates === []) {
            if ($this->types->allowsNull($type)) {
                return null;
            }

            throw new MappingException(sprintf('Value at "%s" does not match union type', $path));
        }

        $last = null;

        foreach ($candidates as $candidate) {
            try {
                if ($candidate instanceof ReflectionNamedType) {
                    return $this->convertNamed($value, $candidate, $path, $xml, $collectionClass, $property);
                }

                if (is_object($value)) {
                    $matches = true;
                    foreach ($candidate->getTypes() as $member) {
                        if (!is_a($value, $member->getName())) {
                            $matches = false;
                            break;
                        }
                    }
                    if ($matches) {
                        return $value;
                    }
                }
            } catch (MappingException $exception) {
                $last = $exception;
            }
        }

        throw new MappingException(
            sprintf('Value at "%s" does not match any union type, got %s', $path, get_debug_type($value)),
            0,
            $last,
        );
    }

    private function convertNamed(
        mixed $value,
        ReflectionNamedType $type,
        string $path,
        bool $xml,
        ?string $collectionClass,
        ?ReflectionProperty $property,
    ): mixed {
        $name = $type->getName();
        $lower = strtolower($name);

        if (($lower === 'self' || $lower === 'static' || $lower === 'parent') && $property !== null) {
            $resolved = $this->types->resolveRelativeName($name, $property);
            if ($resolved === null) {
                throw new MappingException(sprintf('Property at "%s" has invalid parent type', $path));
            }
            $name = $resolved;
            $lower = strtolower($name);
        }

        return match ($lower) {
            'mixed' => $value,
            'int' => $this->scalars->convertInt($value, $path),
            'float' => $this->scalars->convertFloat($value, $path),
            'string' => $this->scalars->convertString($value, $path),
            'bool' => $this->scalars->convertBool($value, $path),
            'true' => $this->scalars->convertLiteralBool($value, true, $path),
            'false' => $this->scalars->convertLiteralBool($value, false, $path),
            'array' => $this->convertArray($value, $path, $xml, $collectionClass),
            'object' => is_object($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be an object, got %s', $path, get_debug_type($value))),
            'iterable' => is_iterable($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be iterable, got %s', $path, get_debug_type($value))),
            'callable' => is_callable($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be callable', $path)),
            'null' => throw new MappingException(sprintf('Value at "%s" must be null', $path)),
            default => $this->convertObjectType($value, $name, $path, $xml, $property),
        };
    }

    private function convertObjectType(
        mixed $value,
        string $name,
        string $path,
        bool $xml,
        ?ReflectionProperty $property,
    ): mixed {
        if (is_a($name, DateTimeInterface::class, true)) {
            return $this->dates->convert($value, $name, $path, $property);
        }

        if (enum_exists($name)) {
            return $this->enums->convert($value, $name, $path);
        }

        if (interface_exists($name) && !class_exists($name)) {
            if ($value instanceof $name) {
                return $value;
            }

            throw new MappingException(sprintf(
                'Value at "%s" must implement %s, got %s',
                $path,
                $name,
                get_debug_type($value),
            ));
        }

        if (class_exists($name)) {
            if ($value instanceof $name) {
                return $value;
            }

            if (is_array($value)) {
                return $this->hydrate($value, $name, $xml, $path);
            }

            if ($xml && is_scalar($value)) {
                return $this->hydrate(['#text' => $value], $name, true, $path);
            }

            throw new MappingException(sprintf(
                'Value at "%s" must be an array to map to %s, got %s',
                $path,
                $name,
                get_debug_type($value),
            ));
        }

        throw new MappingException(sprintf('Unsupported type "%s" at "%s"', $name, $path));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function convertArray(mixed $value, string $path, bool $xml, ?string $collectionClass): array
    {
        if (!is_array($value)) {
            throw new MappingException(sprintf(
                'Value at "%s" must be an array, got %s',
                $path,
                get_debug_type($value),
            ));
        }

        if ($collectionClass === null) {
            return $value;
        }

        $collectionIsEnum = enum_exists($collectionClass);
        if (!$collectionIsEnum && !class_exists($collectionClass)) {
            throw new MappingException(sprintf(
                'Collection class "%s" does not exist at "%s"',
                $collectionClass,
                $path,
            ));
        }

        $result = [];
        foreach ($value as $key => $item) {
            $itemPath = $path . '[' . (string) $key . ']';

            if ($item === null) {
                throw new MappingException(sprintf('Collection item at "%s" must not be null', $itemPath));
            }

            if (is_object($item) && $item instanceof $collectionClass) {
                $result[$key] = $item;
                continue;
            }

            if ($collectionIsEnum) {
                $result[$key] = $this->enums->convert($item, $collectionClass, $itemPath);
                continue;
            }

            if (is_array($item)) {
                $result[$key] = $this->hydrate($item, $collectionClass, $xml, $itemPath);
                continue;
            }

            if ($xml && is_scalar($item)) {
                $result[$key] = $this->hydrate(['#text' => $item], $collectionClass, true, $itemPath);
                continue;
            }

            throw new MappingException(sprintf(
                'Collection item at "%s" must be an array to map to %s, got %s',
                $itemPath,
                $collectionClass,
                get_debug_type($item),
            ));
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function hydrate(array $data, string $class, bool $xml, string $path): object
    {
        return ($this->objectHydrator)($data, $class, $xml, $path);
    }
}
