<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class ApiProperty
{
    /**
     * @param list<mixed>|null $enum
     */
    public function __construct(
        public ?string $name = null,
        public ?string $description = null,
        public ?string $type = null,
        public ?string $format = null,
        public mixed $example = null,
        public mixed $default = null,
        public ?array $enum = null,
        public ?bool $nullable = null,
        public ?bool $required = null,
        public ?bool $readOnly = null,
        public ?bool $writeOnly = null,
        public ?bool $deprecated = null,
    ) {
    }
}
