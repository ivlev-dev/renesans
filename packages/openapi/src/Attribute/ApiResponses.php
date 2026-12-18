<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class ApiResponses
{
    /**
     * @param list<ApiResponse> $responses
     */
    public function __construct(
        public array $responses,
    ) {
    }
}
