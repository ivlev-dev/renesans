<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Internal\Path;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Confirmed implements ConstraintInterface
{
    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        $name = Path::lastSegment($path);
        $confirmationField = ($name === '' ? 'value' : $name) . '_confirmation';
        $resolved = $context->resolveSiblingValue($path, $confirmationField);

        if ($resolved['found'] && $resolved['value'] === $value) {
            return;
        }

        $message = $context->message(
            'confirmed',
            $this->message,
            'This value does not match its confirmation.',
            [
                'value' => $value,
                'confirmedField' => $confirmationField,
                'confirmedValue' => $resolved['found'] ? $resolved['value'] : null,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'confirmed', $value, self::class);
    }
}
