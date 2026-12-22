<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use RuntimeException;

final class QPackBlockedException extends RuntimeException
{
    public function __construct(
        public readonly int $streamId,
        public readonly int $requiredInsertCount,
    ) {
        parent::__construct('QPACK field section is blocked: required insert count ' . $requiredInsertCount);
    }
}
