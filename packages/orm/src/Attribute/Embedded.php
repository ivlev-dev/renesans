<?php

declare(strict_types=1);

namespace Renesans\Orm\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class Embedded
{
    public function __construct(
        public readonly ?string $prefix = null,
    ) {
    }
}
