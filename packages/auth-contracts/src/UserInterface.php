<?php

declare(strict_types=1);

namespace Renesans\Auth\Contracts;

interface UserInterface
{
    public function getAuthIdentifier(): string;

    public function getAuthPassword(): ?string;

    /**
     * @return list<string>
     */
    public function getRoles(): array;

    /**
     * @return list<string>
     */
    public function getPermissions(): array;

    public function withPassword(string $passwordHash): static;
}
