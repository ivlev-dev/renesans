<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

use Renesans\MongoDb\Exception\MongoException;

final class Binary
{
    public function __construct(
        public readonly string $data,
        public readonly int $subtype = 0,
    ) {
        if ($subtype < 0 || $subtype > 255) {
            throw new MongoException('BSON binary subtype must be in range 0..255');
        }
    }
}
