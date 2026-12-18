<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\Exception\MappingException;

final class AssociationUtils
{
    public const CASCADE_VALUES = ['persist', 'remove', 'merge', 'refresh', 'detach', 'all'];

    public const FETCH_VALUES = ['lazy', 'eager'];

    /**
     * @param array<int, mixed> $cascade
     */
    public static function validateCascade(array $cascade): void
    {
        foreach ($cascade as $value) {
            if (!is_string($value) || !in_array($value, self::CASCADE_VALUES, true)) {
                throw new MappingException('Invalid cascade value: ' . (is_string($value) ? $value : get_debug_type($value)));
            }
        }
    }

    public static function validateFetch(string $fetch): void
    {
        if (!in_array($fetch, self::FETCH_VALUES, true)) {
            throw new MappingException("Invalid fetch mode '$fetch', expected 'lazy' or 'eager'");
        }
    }
}
