<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Uuid implements ConstraintInterface
{
    private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    public function __construct(public ?string $message = null)
    {
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (is_string($value) && preg_match(self::PATTERN, $value) === 1) {
            return;
        }

        $message = $context->message(
            'uuid',
            $this->message,
            'This value is not a valid UUID.',
            ['value' => $value],
            $path,
        );
        $context->addViolation($path, $message, 'uuid', $value, self::class);
    }
}
