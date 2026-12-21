<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use DateTimeImmutable;
use DateTimeInterface;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class DateTime implements ConstraintInterface
{
    public function __construct(
        public string $format = 'Y-m-d H:i:s',
        public ?string $message = null,
    ) {
        if ($format === '') {
            throw new \InvalidArgumentException('DateTime format must not be empty');
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if ($value instanceof DateTimeInterface) {
            return;
        }

        if (is_string($value)) {
            $date = DateTimeImmutable::createFromFormat('!' . $this->format, $value);
            if ($date !== false) {
                $errors = DateTimeImmutable::getLastErrors();
                $hasErrors = is_array($errors)
                    && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
                if (!$hasErrors && $date->format($this->format) === $value) {
                    return;
                }
            }
        }

        $message = $context->message(
            'datetime',
            $this->message,
            'This value is not a valid date time.',
            [
                'value' => $value,
                'format' => $this->format,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'datetime', $value, self::class);
    }
}
