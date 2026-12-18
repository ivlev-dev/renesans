<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_PARAMETER)]
final readonly class ApiRequestBody
{
    /**
     * @param array<string, mixed>|null $schema
     */
    public function __construct(
        public ?string $description = null,
        public bool $required = true,
        public string $contentType = 'application/json',
        public ?string $type = null,
        public ?array $schema = null,
        public mixed $example = null,
    ) {
    }
}
