<?php

declare(strict_types=1);

namespace Renesans\Orm;

abstract class SoftDeletableEntity implements SoftDeletableInterface
{
    use SoftDeletableTrait;
}
