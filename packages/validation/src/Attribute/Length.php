<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Length implements ConstraintInterface
{
    public function __construct(
        public ?int $min = null,
        public ?int $max = null,
        public ?string $message = null,
    ) {
        if ($min !== null && $min < 0) {
            throw new InvalidArgumentException('Length min must be greater than or equal to 0');
        }

        if ($max !== null && $max < 0) {
            throw new InvalidArgumentException('Length max must be greater than or equal to 0');
        }

        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException('Length min must be less than or equal to max');
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if (!is_string($value)) {
            return;
        }

        static $hasMbStrlen = null;
        $hasMbStrlen ??= function_exists('mb_strlen');
        $length = $hasMbStrlen
            ? mb_strlen($value, 'UTF-8')
            : (iconv_strlen($value, 'UTF-8') ?: strlen($value));

        $violated = ($this->min !== null && $length < $this->min)
            || ($this->max !== null && $length > $this->max);

        if (!$violated) {
            return;
        }

        $default = match (true) {
            $this->min !== null && $this->max !== null => 'This value must be between {{min}} and {{max}} characters long.',
            $this->min !== null => 'This value must be at least {{min}} characters long.',
            default => 'This value must be at most {{max}} characters long.',
        };

        $message = $context->message(
            'length',
            $this->message,
            $default,
            [
                'value' => $value,
                'min' => $this->min,
                'max' => $this->max,
                'length' => $length,
            ],
            $path,
        );

        $context->addViolation($path, $message, 'length', $value, self::class);
    }
}
