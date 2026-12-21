<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Url implements ConstraintInterface
{
    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false) {
            return;
        }

        $message = $context->message(
            'url',
            $this->message,
            'This value is not a valid URL.',
            ['value' => $value],
            $path,
        );
        $context->addViolation($path, $message, 'url', $value, self::class);
    }
}
