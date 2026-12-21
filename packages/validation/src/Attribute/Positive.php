<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Positive implements ConstraintInterface
{
    public function __construct(
        public ?string $message = null,
        public bool $allowZero = false,
    ) {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        $numeric = is_int($value) || is_float($value) || (is_string($value) && is_numeric($value));

        if ($numeric) {
            $number = (float) $value;
            $valid = $this->allowZero ? $number >= 0.0 : $number > 0.0;
            if ($valid) {
                return;
            }
        }

        $default = $this->allowZero
            ? 'This value must be zero or positive.'
            : 'This value must be positive.';
        $message = $context->message(
            'positive',
            $this->message,
            $default,
            [
                'value' => $value,
                'allowZero' => $this->allowZero,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'positive', $value, self::class);
    }
}
