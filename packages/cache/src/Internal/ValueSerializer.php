<?php

declare(strict_types=1);

namespace Renesans\Cache\Internal;

use Renesans\Cache\Exception\CacheException;
use Throwable;

final class ValueSerializer
{
    private const MAX_DEPTH = 256;

    /** @var array<string, string> */
    private readonly array $allowedClasses;

    /**
     * @param array<array-key, mixed> $allowedClasses
     */
    public function __construct(array $allowedClasses)
    {
        $normalized = [];

        foreach ($allowedClasses as $class) {
            if (!is_string($class)) {
                throw new CacheException('Allowed cache classes must be class names');
            }

            $stripped = ltrim($class, '\\');

            if ($stripped === '') {
                throw new CacheException('Allowed cache classes must be non-empty class names');
            }

            $normalized[strtolower($stripped)] = $stripped;
        }

        $this->allowedClasses = $normalized;
    }

    public function encode(mixed $value): string
    {
        $problem = $this->findDisallowed($value);
        if ($problem !== null) {
            throw new CacheException('Unable to serialize cache value: ' . $problem);
        }

        try {
            return serialize($value);
        } catch (Throwable $error) {
            throw new CacheException('Unable to serialize cache value', 0, $error);
        }
    }

    /**
     * @return array{valid: bool, value: mixed}
     */
    public function decode(string $raw): array
    {
        try {
            $value = self::quietMixed(fn (): mixed => unserialize($raw, ['allowed_classes' => array_values($this->allowedClasses)]));
        } catch (Throwable) {
            return ['valid' => false, 'value' => null];
        }

        if ($value === false && $raw !== serialize(false)) {
            return ['valid' => false, 'value' => null];
        }

        if ($this->findDisallowed($value) !== null) {
            return ['valid' => false, 'value' => null];
        }

        return ['valid' => true, 'value' => $value];
    }

    private function findDisallowed(mixed $value): ?string
    {
        $seenObjects = [];

        return $this->scan($value, 0, $seenObjects);
    }

    /**
     * @param array<int, true> $seenObjects
     */
    private function scan(mixed $value, int $depth, array &$seenObjects): ?string
    {
        if ($depth > self::MAX_DEPTH) {
            return 'value is nested too deeply';
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $problem = $this->scan($item, $depth + 1, $seenObjects);
                if ($problem !== null) {
                    return $problem;
                }
            }

            return null;
        }

        if (!is_object($value)) {
            return null;
        }

        if ($value instanceof \__PHP_Incomplete_Class) {
            return 'value contains an object of a class that is not allowed';
        }

        $class = $value::class;
        if (!isset($this->allowedClasses[strtolower(ltrim($class, '\\'))])) {
            return sprintf('class %s is not allowed', $class);
        }

        $objectId = spl_object_id($value);
        if (isset($seenObjects[$objectId])) {
            return null;
        }
        $seenObjects[$objectId] = true;

        foreach ((array) $value as $item) {
            $problem = $this->scan($item, $depth + 1, $seenObjects);
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    private static function quietMixed(callable $operation): mixed
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
