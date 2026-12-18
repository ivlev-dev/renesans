<?php

declare(strict_types=1);

namespace Renesans\MongoDb;

final class DeleteResult
{
    public function __construct(
        public readonly int $deletedCount,
    ) {
    }
}
