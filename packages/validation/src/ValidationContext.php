<?php

declare(strict_types=1);

namespace Renesans\Validation;

final class ValidationContext
{
    /** @var list<Violation> */
    private array $violations = [];

    /**
     * @param list<string>|null $groups
     */
    public function __construct(
        private readonly mixed $root,
        private readonly ?array $groups = null,
    ) {
    }

    public function addViolation(
        string $path,
        string $message,
        string $code,
        mixed $invalidValue = null,
        ?string $constraintClass = null,
    ): void {
        $this->violations[] = new Violation($path, $message, $code, $invalidValue, $constraintClass);
    }

    /**
     * @return list<Violation>
     */
    public function getViolations(): array
    {
        return $this->violations;
    }

    public function getRoot(): mixed
    {
        return $this->root;
    }

    /**
     * @return list<string>|null
     */
    public function getGroups(): ?array
    {
        return $this->groups;
    }

    public function isGroupActive(string ...$groups): bool
    {
        if ($this->groups === null || $this->groups === []) {
            return true;
        }

        if ($groups === []) {
            return true;
        }

        return array_intersect($groups, $this->groups) !== [];
    }
}
