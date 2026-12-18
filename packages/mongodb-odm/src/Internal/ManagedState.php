<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Internal;

use Renesans\MongoDb\Odm\ClassMetadata;

final class ManagedState
{
    /**
     * @param array<string, mixed> $snapshot
     */
    public function __construct(
        public readonly object $document,
        public readonly ClassMetadata $metadata,
        public bool $isNew,
        public bool $removed,
        public array $snapshot,
    ) {
    }
}
