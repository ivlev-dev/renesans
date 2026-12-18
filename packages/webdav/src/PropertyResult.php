<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final readonly class PropertyResult
{
    public function __construct(
        public PropertyName $name,
        public int $status,
    ) {
    }
}
