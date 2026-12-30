<?php

declare(strict_types=1);

namespace Renesans\Http\Serialization;

use BackedEnum;
use DateTimeInterface;
use JsonSerializable;
use Stringable;
use Traversable;
use UnitEnum;

/**
 * Dependency-free normalizer for arrays, scalars, JsonSerializable values,
 * dates, enums, traversables and plain DTOs with public properties.
 */
final class DefaultPayloadNormalizer implements PayloadNormalizerInterface
{
    public function normalize(mixed $value, bool $xml = false): mixed
    {
        $seen = [];

        return $this->normalizeValue($value, $seen);
    }

    /**
     * @param array<int, true> $seen
     */
    private function normalizeValue(mixed $value, array &$seen): mixed
    {
        if ($value === null || \is_scalar($value)) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof UnitEnum) {
            return $value instanceof BackedEnum ? $value->value : $value->name;
        }

        if ($value instanceof JsonSerializable) {
            $id = \spl_object_id($value);

            if (isset($seen[$id])) {
                throw new SerializationException('Circular reference detected while normalizing payload');
            }

            $seen[$id] = true;

            try {
                return $this->normalizeValue($value->jsonSerialize(), $seen);
            } finally {
                unset($seen[$id]);
            }
        }

        if (\is_array($value)) {
            $result = null;

            foreach ($value as $key => $item) {
                if ($item === null || \is_scalar($item)) {
                    continue;
                }

                $normalized = $this->normalizeValue($item, $seen);

                if ($normalized !== $item) {
                    if ($result === null) {
                        $result = $value;
                    }

                    $result[$key] = $normalized;
                }
            }

            return $result ?? $value;
        }

        if ($value instanceof Traversable) {
            $result = [];

            foreach ($value as $key => $item) {
                $result[$key] = $item === null || \is_scalar($item)
                    ? $item
                    : $this->normalizeValue($item, $seen);
            }

            return $result;
        }

        if (\is_object($value)) {
            $id = \spl_object_id($value);

            if (isset($seen[$id])) {
                throw new SerializationException('Circular reference detected while normalizing payload');
            }

            $seen[$id] = true;

            try {
                $properties = \get_object_vars($value);

                if ($properties === []) {
                    if ($value instanceof Stringable) {
                        return (string) $value;
                    }

                    return new \stdClass();
                }

                $result = [];

                foreach ($properties as $key => $item) {
                    $result[$key] = $item === null || \is_scalar($item)
                        ? $item
                        : $this->normalizeValue($item, $seen);
                }

                return $result;
            } finally {
                unset($seen[$id]);
            }
        }

        throw new SerializationException(\sprintf('Unable to serialize value of type %s', \get_debug_type($value)));
    }
}
