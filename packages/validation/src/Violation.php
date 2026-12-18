<?php

declare(strict_types=1);

namespace Renesans\Validation;

final readonly class Violation
{
    public function __construct(
        public string $propertyPath,
        public string $message,
        public string $code,
        public mixed $invalidValue = null,
        public ?string $constraintClass = null,
    ) {
    }

    public function getPropertyPath(): string
    {
        return $this->propertyPath;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getInvalidValue(): mixed
    {
        return $this->invalidValue;
    }

    public function getConstraintClass(): ?string
    {
        return $this->constraintClass;
    }
}
