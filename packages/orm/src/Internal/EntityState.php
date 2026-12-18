<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

final class EntityState
{
    /**
     * @param array<string, mixed> $snapshot
     */
    public function __construct(
        public readonly string $class,
        public array $snapshot,
    ) {
    }
}
