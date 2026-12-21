<?php

declare(strict_types=1);

namespace Renesans\Validation;

use InvalidArgumentException;

final class ValidationResult
{
    /** @var list<Violation> */
    private readonly array $violations;

    /**
     * @param array<int, mixed> $violations
     */
    public function __construct(array $violations = [])
    {
        if ($violations === []) {
            $this->violations = [];

            return;
        }

        $list = [];
        foreach ($violations as $violation) {
            if (!$violation instanceof Violation) {
                throw new InvalidArgumentException('ValidationResult accepts only Violation instances');
            }
            $list[] = $violation;
        }

        $this->violations = $list;
    }

    public function isValid(): bool
    {
        return $this->violations === [];
    }

    /**
     * @return list<Violation>
     */
    public function getViolations(): array
    {
        return $this->violations;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getErrors(): array
    {
        $errors = [];
        foreach ($this->violations as $violation) {
            $errors[$violation->propertyPath][] = $violation->message;
        }

        return $errors;
    }

    /**
     * Alias for getErrors(), convenient for JSON error responses.
     *
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->getErrors();
    }

    /**
     * Structured field => messages map suitable for an HTTP 422 JSON body.
     *
     * @return array<string, list<string>>
     */
    public function toArray(): array
    {
        return $this->getErrors();
    }

    public function firstViolation(): ?Violation
    {
        return $this->violations[0] ?? null;
    }

    public function count(): int
    {
        return count($this->violations);
    }

    public function hasViolation(string $path): bool
    {
        foreach ($this->violations as $violation) {
            if ($violation->propertyPath === $path) {
                return true;
            }
        }

        return false;
    }
}
