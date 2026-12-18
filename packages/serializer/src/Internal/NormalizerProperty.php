<?php

declare(strict_types=1);

namespace Renesans\Serializer\Internal;

use Closure;
use ReflectionProperty;

final class NormalizerProperty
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
        public readonly ?string $dateFormat,
        public readonly ReflectionProperty $reflection,
        public readonly Closure $getter,
        public readonly bool $public,
    ) {
    }
}
