<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Internal\MessageFormatter;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Required implements ConstraintInterface
{
    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value !== null) {
            return;
        }

        $message = $this->message ?? 'This value is required.';
        $context->addViolation(
            $path,
            MessageFormatter::format($message, ['value' => $value]),
            'required',
            $value,
            self::class,
        );
    }
}
