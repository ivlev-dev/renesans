<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

final class Int64
{
    public function __construct(
        public readonly int $value,
    ) {
    }
}
