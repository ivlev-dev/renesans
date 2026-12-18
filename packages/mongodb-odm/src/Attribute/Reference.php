<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Attribute;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Reference
{
    public function __construct(
        public readonly string $targetDocument,
        public readonly ?string $name = null,
        public readonly bool $many = false,
    ) {
    }
}
