<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Internal;

use Renesans\MongoDb\Odm\ClassMetadata;
use WeakReference;

final class ManagedState
{
    /** @var WeakReference<object> */
    public readonly WeakReference $documentReference;

    /**
     * @param array<string, mixed> $snapshot
     */
    public function __construct(
        object $document,
        public readonly ClassMetadata $metadata,
        public bool $isNew,
        public bool $removed,
        public array $snapshot,
        public mixed $originalId = null,
    ) {
        $this->documentReference = WeakReference::create($document);
    }

    public function document(): ?object
    {
        return $this->documentReference->get();
    }
}
