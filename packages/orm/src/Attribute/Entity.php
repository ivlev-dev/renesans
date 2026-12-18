<?php

declare(strict_types=1);

namespace Renesans\Orm\Attribute;

use Attribute;
use Renesans\Orm\Exception\MappingException;

#[Attribute(Attribute::TARGET_CLASS)]
final class Entity
{
    public function __construct(
        public readonly ?string $table = null,
    ) {
        if ($table !== null && trim($table) === '') {
            throw new MappingException('Entity table name must not be empty');
        }
    }
}
