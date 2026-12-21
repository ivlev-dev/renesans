<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Valid implements ConstraintInterface
{
    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        $context->validateNested($value, $path);
    }
}
