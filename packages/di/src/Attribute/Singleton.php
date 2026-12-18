<?php

declare(strict_types=1);

namespace Renesans\DI\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final class Singleton
{
}
