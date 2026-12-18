<?php

declare(strict_types=1);

namespace Renesans\Serializer\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class XmlAttribute
{
    public function __construct(
        public readonly ?string $name = null,
    ) {
    }
}
