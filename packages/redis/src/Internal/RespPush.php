<?php

declare(strict_types=1);

namespace Renesans\Redis\Internal;

final class RespPush
{
    /**
     * @param list<mixed> $items
     */
    public function __construct(
        public readonly array $items,
    ) {
    }
}
