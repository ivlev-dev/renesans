<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Document
{
    public function __construct(
        public readonly ?string $collection = null,
    ) {
    }
}
