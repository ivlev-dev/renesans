<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

/**
 * Helpers for inspecting generated schema arrays.
 *
 * @internal
 */
final class SchemaArrayUtil
{
    /**
     * @param array<mixed> $schema
     */
    public static function containsRef(array $schema): bool
    {
        foreach ($schema as $key => $value) {
            if ($key === '$ref') {
                return true;
            }

            if (is_array($value) && self::containsRef($value)) {
                return true;
            }
        }

        return false;
    }
}
