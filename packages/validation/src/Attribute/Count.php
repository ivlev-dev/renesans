<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Countable;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Count implements ConstraintInterface
{
    public function __construct(
        public int $min = 0,
        public ?int $max = null,
        public ?string $message = null,
    ) {
        if ($min < 0) {
            throw new InvalidArgumentException('Count min must be greater than or equal to 0');
        }

        if ($max !== null && $max < 0) {
            throw new InvalidArgumentException('Count max must be greater than or equal to 0');
        }

        if ($max !== null && $min > $max) {
            throw new InvalidArgumentException('Count min must be less than or equal to max');
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (!is_array($value) && !$value instanceof Countable) {
            $message = $context->message(
                'count',
                $this->message,
                'This value must be countable.',
                [
                    'value' => $value,
                    'min' => $this->min,
                    'max' => $this->max,
                ],
                $path,
            );
            $context->addViolation($path, $message, 'count', $value, self::class);

            return;
        }

        $count = count($value);
        $violated = $count < $this->min || ($this->max !== null && $count > $this->max);

        if (!$violated) {
            return;
        }

        $default = match (true) {
            $this->max !== null => 'This value must contain between {{min}} and {{max}} items.',
            default => 'This value must contain at least {{min}} items.',
        };

        $message = $context->message(
            'count',
            $this->message,
            $default,
            [
                'value' => $value,
                'min' => $this->min,
                'max' => $this->max,
                'count' => $count,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'count', $value, self::class);
    }
}
