<?php

declare(strict_types=1);

namespace Renesans\Serializer\Internal;

use Closure;
use ReflectionProperty;

final class DenormalizerProperty
{
    /**
     * @param array{item: string, wrapper: string|null}|null $xmlList
     */
    public function __construct(
        public readonly string $name,
        public readonly string $key,
        public readonly ?string $xmlAttributeKey,
        public readonly bool $xmlValue,
        public readonly ?array $xmlList,
        public readonly ?string $collectionClass,
        public readonly ?string $dateFormat,
        public readonly ReflectionProperty $reflection,
        public readonly Closure $setter,
        public readonly bool $directAssign,
        public readonly mixed $type,
        public readonly string $kind,
        public readonly mixed $typeName,
        public readonly bool $allowsNull,
        public readonly mixed $dateTarget,
    ) {
    }
}
