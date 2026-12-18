<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Renesans\Http2\ErrorCode;
use RuntimeException;

final class Http2ConnectionError extends RuntimeException
{
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : $errorCode->name);
    }
}
