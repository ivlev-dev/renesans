<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER | Attribute::IS_REPEATABLE)]
final readonly class ApiExample
{
    public function __construct(
        public mixed $value,
        public ?string $name = null,
        public ?string $summary = null,
        public ?string $description = null,
    ) {
    }
}
