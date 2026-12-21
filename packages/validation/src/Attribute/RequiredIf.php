<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class RequiredIf implements ConstraintInterface
{
    public function __construct(
        public string $field,
        public mixed $value = true,
        public ?string $message = null,
    ) {
        if ($field === '') {
            throw new InvalidArgumentException('RequiredIf requires a non-empty field name');
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value !== null) {
            return;
        }

        $resolved = $context->resolveSiblingValue($path, $this->field);
        if (!$resolved['found'] || $resolved['value'] !== $this->value) {
            return;
        }

        $message = $context->message(
            'required_if',
            $this->message,
            'This value is required.',
            [
                'value' => $value,
                'otherField' => $this->field,
                'otherValue' => $this->value,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'required_if', $value, self::class);
    }
}
