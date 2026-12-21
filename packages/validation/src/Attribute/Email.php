<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Email implements ConstraintInterface
{
    private const SAFE_PATTERN = '/\A[A-Za-z0-9_%+\-]+(?:\.[A-Za-z0-9_%+\-]+)*@(?:[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}\z/';

    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (is_string($value)) {
            $length = strlen($value);

            if (
                $length >= 6
                && $length <= 254
                && preg_match(self::SAFE_PATTERN, $value) === 1
                && strpos($value, '@') <= 64
            ) {
                return;
            }

            if (filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
                return;
            }
        }

        $message = $context->message(
            'email',
            $this->message,
            'This value is not a valid email address.',
            ['value' => $value],
            $path,
        );
        $context->addViolation($path, $message, 'email', $value, self::class);
    }
}
