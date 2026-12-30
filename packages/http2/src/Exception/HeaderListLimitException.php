<?php

declare(strict_types=1);

namespace Renesans\Http2\Exception;

final class HeaderListLimitException extends CompressionException
{
    public function __construct(
        string $message,
        public readonly bool $countExceeded,
    ) {
        parent::__construct($message);
    }
}
