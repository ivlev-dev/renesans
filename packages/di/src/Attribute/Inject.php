<?php

declare(strict_types=1);

namespace Renesans\DI\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final class Inject
{
    public function __construct(public readonly ?string $id = null)
    {
    }
}
