<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Same implements ConstraintInterface
{
    public function __construct(
        public string $field,
        public ?string $message = null,
    ) {
        if ($field === '') {
            throw new InvalidArgumentException('Same requires a non-empty field name');
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        $resolved = $context->resolveSiblingValue($path, $this->field);
        if ($resolved['found'] && $resolved['value'] === $value) {
            return;
        }

        $message = $context->message(
            'same',
            $this->message,
            'This value must match the value of {{otherField}}.',
            [
                'value' => $value,
                'otherField' => $this->field,
                'otherValue' => $resolved['found'] ? $resolved['value'] : null,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'same', $value, self::class);
    }
}
