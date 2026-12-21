<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Different implements ConstraintInterface
{
    public function __construct(
        public string $field,
        public ?string $message = null,
    ) {
        if ($field === '') {
            throw new InvalidArgumentException('Different requires a non-empty field name');
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        $resolved = $context->resolveSiblingValue($path, $this->field);
        if (!$resolved['found'] || $resolved['value'] !== $value) {
            return;
        }

        $message = $context->message(
            'different',
            $this->message,
            'This value must be different from {{otherField}}.',
            [
                'value' => $value,
                'otherField' => $this->field,
                'otherValue' => $resolved['value'],
            ],
            $path,
        );
        $context->addViolation($path, $message, 'different', $value, self::class);
    }
}
