<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

final readonly class IfList
{
    /**
     * @param list<IfCondition> $conditions
     */
    public function __construct(
        public array $conditions,
        public ?string $tag = null,
    ) {
    }

    public function isUntagged(): bool
    {
        return $this->tag === null;
    }
}
