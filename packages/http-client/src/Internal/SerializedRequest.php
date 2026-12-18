<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

final class SerializedRequest
{
    public function __construct(
        public readonly string $data,
        public readonly bool $closeRequested,
    ) {
    }
}
