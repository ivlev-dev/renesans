<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class ApiSecurity
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public string $name,
        public array $scopes = [],
    ) {
    }
}
