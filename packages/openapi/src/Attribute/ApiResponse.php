<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class ApiResponse
{
    /**
     * @param array<string, mixed>|null $schema
     * @param array<string, array<string, mixed>> $headers
     */
    public function __construct(
        public int|string $status = 200,
        public string $description = '',
        public ?string $type = null,
        public string $contentType = 'application/json',
        public ?array $schema = null,
        public array $headers = [],
        public mixed $example = null,
    ) {
    }
}
