<?php

declare(strict_types=1);

namespace Renesans\Orm\Collection\Internal;

/**
 * Maintains multiset counts for values that can be mapped to a scalar key,
 * enabling O(1) strict containment checks while preserving collection order.
 * Floats, arrays and resources fall back to linear strict search.
 */
final class ElementIndex
{
    /** @var array<string, int> */
    private array $counts = [];

    /**
     * @param list<mixed> $elements
     */
    public function rebuild(array $elements): void
    {
        $this->counts = [];

        foreach ($elements as $element) {
            $this->add($element);
        }
    }

    public function add(mixed $value): void
    {
        $key = self::key($value);

        if ($key !== null) {
            $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
        }
    }

    public function remove(mixed $value): void
    {
        $key = self::key($value);

        if ($key !== null && isset($this->counts[$key])) {
            $count = $this->counts[$key] - 1;

            if ($count <= 0) {
                unset($this->counts[$key]);
            } else {
                $this->counts[$key] = $count;
            }
        }
    }

    /**
     * @param list<mixed> $elements
     */
    public function contains(mixed $value, array $elements): bool
    {
        $key = self::key($value);

        if ($key !== null) {
            return isset($this->counts[$key]);
        }

        return in_array($value, $elements, true);
    }

    public function clear(): void
    {
        $this->counts = [];
    }

    private static function key(mixed $value): ?string
    {
        if (\is_object($value)) {
            return 'o:' . \spl_object_id($value);
        }

        if (\is_int($value)) {
            return 'i:' . $value;
        }

        if (\is_string($value)) {
            return 's:' . $value;
        }

        if (\is_bool($value)) {
            return $value ? 'b:1' : 'b:0';
        }

        if ($value === null) {
            return 'n:';
        }

        return null;
    }
}
