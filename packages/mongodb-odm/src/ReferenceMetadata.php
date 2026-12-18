<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm;

final class ReferenceMetadata
{
    public function __construct(
        public readonly string $targetClass,
        public readonly string $name,
        public readonly bool $many = false,
    ) {
    }

    public function getTargetClass(): string
    {
        return $this->targetClass;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function isMany(): bool
    {
        return $this->many;
    }
}
