<?php

declare(strict_types=1);

namespace Renesans\Orm\Attribute;

use Attribute;
use Renesans\Orm\Exception\MappingException;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class Version
{
    public function __construct()
    {
    }
}
