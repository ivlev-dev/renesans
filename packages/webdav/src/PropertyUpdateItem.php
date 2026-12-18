<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final readonly class PropertyUpdateItem
{
    public function __construct(
        public bool $set,
        public PropertyName $name,
        public string $xmlValue = '',
    ) {
    }
}
