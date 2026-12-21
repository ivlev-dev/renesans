<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Range implements ConstraintInterface
{
    public function __construct(
        public int|float|null $min = null,
        public int|float|null $max = null,
        public ?string $message = null,
    ) {
        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException('Range min must be less than or equal to max');
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            $message = $context->message(
                'range',
                $this->message,
                'This value must be a number.',
                [
                    'value' => $value,
                    'min' => $this->min,
                    'max' => $this->max,
                ],
                $path,
            );
            $context->addViolation($path, $message, 'range', $value, self::class);

            return;
        }

        $number = (float) $value;
        $violated = ($this->min !== null && $number < $this->min)
            || ($this->max !== null && $number > $this->max);

        if (!$violated) {
            return;
        }

        $default = match (true) {
            $this->min !== null && $this->max !== null => 'This value must be between {{min}} and {{max}}.',
            $this->min !== null => 'This value must be at least {{min}}.',
            default => 'This value must be at most {{max}}.',
        };

        $message = $context->message(
            'range',
            $this->message,
            $default,
            [
                'value' => $value,
                'min' => $this->min,
                'max' => $this->max,
            ],
            $path,
        );

        $context->addViolation($path, $message, 'range', $value, self::class);
    }
}
