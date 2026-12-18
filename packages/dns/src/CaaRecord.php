<?php

declare(strict_types=1);

namespace Renesans\Dns;

final class CaaRecord
{
    public function __construct(
        public readonly int $flags,
        public readonly string $tag,
        public readonly string $value,
    ) {
        if ($flags < 0 || $flags > 255) {
            throw new \InvalidArgumentException('CAA flags must be between 0 and 255');
        }

        $tagLength = \strlen($tag);

        if ($tagLength < 1 || $tagLength > 255) {
            throw new \InvalidArgumentException('CAA tag length must be between 1 and 255 bytes');
        }
    }
}
