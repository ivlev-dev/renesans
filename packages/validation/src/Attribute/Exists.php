<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use LogicException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Exists implements ConstraintInterface
{
    public function __construct(
        public string $resource,
        public string $column,
        public ?string $message = null,
    ) {
        if ($resource === '' || $column === '') {
            throw new InvalidArgumentException('Exists requires non-empty resource and column');
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        $checker = $context->getPresenceChecker();
        if ($checker === null) {
            throw new LogicException('Exists constraint requires a presence checker configured on the Validator');
        }

        if ($checker->exists($this->resource, $this->column, $value)) {
            return;
        }

        $message = $context->message(
            'exists',
            $this->message,
            'This value does not exist.',
            [
                'value' => $value,
                'resource' => $this->resource,
                'column' => $this->column,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'exists', $value, self::class);
    }
}
