<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ApiSchema
{
    /**
     * @param array<string, mixed>|bool|null $additionalProperties
     */
    public function __construct(
        public ?string $name = null,
        public ?string $title = null,
        public ?string $description = null,
        public mixed $example = null,
        public ?bool $deprecated = null,
        public array|bool|null $additionalProperties = null,
    ) {
    }
}
