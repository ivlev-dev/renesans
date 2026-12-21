<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Internal\MessageFormatter;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class In implements ConstraintInterface
{
    /**
     * @param array<int|string, mixed> $choices
     */
    public function __construct(
        public array $choices,
        public ?string $message = null,
        public bool $strict = true,
    ) {
        if ($choices === []) {
            throw new InvalidArgumentException('In requires at least one choice');
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (in_array($value, $this->choices, $this->strict)) {
            return;
        }

        $message = $context->message(
            'in',
            $this->message,
            'This value is not in the allowed list.',
            [
                'value' => $value,
                'choices' => MessageFormatter::choices($this->choices),
            ],
            $path,
        );
        $context->addViolation($path, $message, 'in', $value, self::class);
    }
}
