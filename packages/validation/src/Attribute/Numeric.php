<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Numeric implements ConstraintInterface
{
    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return;
        }

        $message = $context->message(
            'numeric',
            $this->message,
            'This value must be numeric.',
            ['value' => $value],
            $path,
        );
        $context->addViolation($path, $message, 'numeric', $value, self::class);
    }
}
