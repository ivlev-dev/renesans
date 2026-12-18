<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Internal\MessageFormatter;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class NotBlank implements ConstraintInterface
{
    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        $blank = $value === null
            || (is_string($value) && trim($value) === '')
            || (is_array($value) && $value === []);

        if (!$blank) {
            return;
        }

        $message = $this->message ?? 'This value must not be blank.';
        $context->addViolation(
            $path,
            MessageFormatter::format($message, ['value' => $value]),
            'not_blank',
            $value,
            self::class,
        );
    }
}
