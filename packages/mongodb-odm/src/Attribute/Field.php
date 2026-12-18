<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Attribute;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Field
{
    public function __construct(
        public readonly ?string $name = null,
    ) {
    }
}
