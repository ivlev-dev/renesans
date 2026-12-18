<?php

declare(strict_types=1);

namespace Renesans\DI\Internal;

final class ParameterDescriptor
{
    public const TYPE_NONE = 0;
    public const TYPE_BUILTIN = 1;
    public const TYPE_CLASS = 2;
    public const TYPE_UNION = 3;
    public const TYPE_INTERSECTION = 4;

    /**
     * @param list<string> $classCandidates
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $variadic,
        public readonly bool $hasDefault,
        public readonly mixed $defaultValue,
        public readonly bool $allowsNull,
        public readonly int $typeKind,
        public readonly array $classCandidates,
        public readonly ?string $injectId,
    ) {
    }
}
