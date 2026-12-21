<?php

declare(strict_types=1);

namespace Renesans\Validation\Attribute;

use Attribute;
use InvalidArgumentException;
use LogicException;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationContext;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class Unique implements ConstraintInterface
{
    public function __construct(
        public string $resource,
        public string $column,
        public ?string $ignoreColumn = null,
        public mixed $ignoreValue = null,
        public ?string $ignoreValueField = null,
        public ?string $message = null,
    ) {
        if ($resource === '' || $column === '') {
            throw new InvalidArgumentException('Unique requires non-empty resource and column');
        }

        if ($ignoreColumn !== null && $ignoreColumn === '') {
            throw new InvalidArgumentException('Unique ignore column must not be empty');
        }
    }

    public function validate(mixed $value, string $path, ValidationContext $context): void
    {
        if ($value === null) {
            return;
        }

        $checker = $context->getPresenceChecker();
        if ($checker === null) {
            throw new LogicException('Unique constraint requires a presence checker configured on the Validator');
        }

        $ignoreValue = $this->ignoreValue;
        if ($this->ignoreValueField !== null) {
            $resolved = $context->resolveSiblingValue($path, $this->ignoreValueField);
            if ($resolved['found']) {
                $ignoreValue = $resolved['value'];
            }
        }

        if (!$checker->exists($this->resource, $this->column, $value, $this->ignoreColumn, $ignoreValue)) {
            return;
        }

        $message = $context->message(
            'unique',
            $this->message,
            'This value has already been taken.',
            [
                'value' => $value,
                'resource' => $this->resource,
                'column' => $this->column,
            ],
            $path,
        );
        $context->addViolation($path, $message, 'unique', $value, self::class);
    }
}
