<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

use Renesans\Reflection\AttributeMetadata;
use Throwable;

/**
 * Instantiates reflection attributes without failing generation on invalid attributes.
 *
 * @internal
 */
final class SchemaAttributeReader
{
    public static function instantiate(AttributeMetadata $attribute): ?object
    {
        try {
            return $attribute->instantiate();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param list<AttributeMetadata> $attributes
     */
    public static function findAttributeInstance(array $attributes, string $class): ?object
    {
        foreach ($attributes as $attribute) {
            if (strcasecmp(ltrim($attribute->name, '\\'), ltrim($class, '\\')) !== 0) {
                continue;
            }

            return self::instantiate($attribute);
        }

        return null;
    }
}
