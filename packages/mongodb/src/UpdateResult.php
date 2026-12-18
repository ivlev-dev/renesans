<?php

declare(strict_types=1);

namespace Renesans\MongoDb;

use Renesans\MongoDb\Bson\ObjectId;

final class UpdateResult
{
    public function __construct(
        public readonly int $matchedCount,
        public readonly int $modifiedCount,
        public readonly ObjectId|string|int|null $upsertedId = null,
    ) {
    }

    public function wasUpserted(): bool
    {
        return $this->upsertedId !== null;
    }
}
