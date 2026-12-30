<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

final class DBPointer
{
    public function __construct(
        public readonly string $namespace,
        public readonly ObjectId $id,
    ) {
    }
}
