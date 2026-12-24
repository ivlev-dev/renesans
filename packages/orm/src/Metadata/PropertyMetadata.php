<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata;

final class PropertyMetadata
{
    public function __construct(
        public readonly string $propertyName,
        public readonly string $columnName,
        public readonly string $type,
        public readonly bool $primary = false,
        public readonly bool $generated = false,
        public readonly bool $nullable = false,
        public readonly ?int $length = null,
        public readonly ?int $precision = null,
        public readonly ?int $scale = null,
        public readonly mixed $default = null,
        public readonly bool $isVersion = false,
        public readonly bool $unique = false,
        public readonly string $declaringClass = '',
        public readonly ?string $enumClass = null,
    ) {
    }

    public function isEnum(): bool
    {
        return $this->enumClass !== null;
    }
}
