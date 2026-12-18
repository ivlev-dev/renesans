<?php

declare(strict_types=1);

namespace Renesans\Serializer\Attribute;

use Attribute;
use DateTimeInterface;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class DateTimeFormat
{
    public function __construct(
        public readonly string $format = DateTimeInterface::ATOM,
    ) {
    }
}
