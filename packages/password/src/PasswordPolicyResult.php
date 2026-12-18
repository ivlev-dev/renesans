<?php

declare(strict_types=1);

namespace Renesans\Password;

final readonly class PasswordPolicyResult
{
    /**
     * @param list<string> $errors
     */
    public function __construct(
        private array $errors = [],
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * @return list<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    public function firstError(): ?string
    {
        return $this->errors[0] ?? null;
    }

    public function count(): int
    {
        return count($this->errors);
    }
}
