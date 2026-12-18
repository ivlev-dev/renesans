<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests\Fixtures;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER | Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final class MarkerAttribute
{
    public function __construct(
        public readonly string $name = '',
        public readonly int $priority = 0,
        public readonly mixed $extra = null,
    ) {
    }
}

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER | Attribute::IS_REPEATABLE)]
final class AnotherAttribute
{
    public function __construct(
        public readonly string $value,
    ) {
    }
}

enum FixtureStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
}
