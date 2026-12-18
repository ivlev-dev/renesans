<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final readonly class PropfindResponse
{
    /**
     * @param list<DavProperty> $properties
     * @param list<PropertyName> $missing
     */
    public function __construct(
        public string $href,
        public array $properties = [],
        public array $missing = [],
        public bool $propname = false,
    ) {
    }
}
