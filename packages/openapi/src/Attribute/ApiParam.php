<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER | Attribute::IS_REPEATABLE)]
final readonly class ApiParam
{
    /**
     * @param list<mixed>|null $enum
     * @param array<string, mixed>|null $schema
     */
    public function __construct(
        public string $name,
        public ?string $in = null,
        public ?string $description = null,
        public ?bool $required = null,
        public ?string $type = null,
        public ?string $format = null,
        public mixed $default = null,
        public mixed $example = null,
        public ?array $enum = null,
        public ?array $schema = null,
        public bool $deprecated = false,
    ) {
    }
}
