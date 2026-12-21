<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Boolean implements ConstraintInterface
{
    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (is_bool($value) || $value === 0 || $value === 1) {
            return;
        }

        if (is_string($value)) {
            $lower = strtolower($value);
            if ($lower === '0' || $lower === '1' || $lower === 'true' || $lower === 'false') {
                return;
            }
        }

        $message = $context->message(
            'boolean',
            $this->message,
            'This value must be a boolean.',
            ['value' => $value],
            $path,
        );
        $context->addViolation($path, $message, 'boolean', $value, self::class);
    }
}
