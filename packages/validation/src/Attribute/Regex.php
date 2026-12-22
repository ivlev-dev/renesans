<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Regex implements ConstraintInterface
{
    public function __construct(
        public string $pattern,
        public ?string $message = null,
    ) {
        // Invalid caller-supplied pattern is expected; failure is reported via false.
        if (@preg_match($pattern, '') === false) {
            throw new InvalidArgumentException('Invalid regular expression pattern: ' . $pattern);
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        if (is_string($value) && preg_match($this->pattern, $value) === 1) {
            return;
        }

        $message = $context->message(
            'regex',
            $this->message,
            'This value does not match the required pattern.',
            [
                'value' => $value,
                'pattern' => $this->pattern,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'regex', $value, self::class);
    }
}
