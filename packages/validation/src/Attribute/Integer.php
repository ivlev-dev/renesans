<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Integer implements ConstraintInterface
{
    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        $valid = is_int($value)
            || (is_float($value) && is_finite($value) && floor($value) === $value)
            || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1);

        if ($valid) {
            return;
        }

        $message = $context->message(
            'integer',
            $this->message,
            'This value must be an integer.',
            ['value' => $value],
            $path,
        );
        $context->addViolation($path, $message, 'integer', $value, self::class);
    }
}
