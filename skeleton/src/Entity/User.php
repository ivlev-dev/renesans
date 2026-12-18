<?php

declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use LogicException;
use Renesans\Auth\UserInterface;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;

#[Entity(table: 'users')]
final class User implements UserInterface
{
    /**
     * @var list<string>
     */
    public const array DEFAULT_ROLES = ['user'];

    /**
     * @var list<string>
     */
    public const array DEFAULT_PERMISSIONS = ['profile.view', 'api-tokens.manage'];

    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name;

    #[Column(type: 'string', length: 150, nullable: true, unique: true)]
    private ?string $email = null;

    #[Column(type: 'string', length: 255, nullable: true)]
    private ?string $passwordHash = null;

    /**
     * @var list<string>
     */
    #[Column(type: 'json')]
    private array $roles = self::DEFAULT_ROLES;

    /**
     * @var list<string>
     */
    #[Column(type: 'json')]
    private array $permissions = self::DEFAULT_PERMISSIONS;

    #[Column(type: 'datetime', nullable: true)]
    private ?DateTimeImmutable $emailVerifiedAt = null;

    #[Column(type: 'datetime', nullable: true)]
    private ?DateTimeImmutable $createdAt = null;

    public function __construct(string $name, ?string $email = null)
    {
        $this->name = $name;
        $this->email = $email;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): void
    {
        $this->email = $email;
    }

    public function getPasswordHash(): ?string
    {
        return $this->passwordHash;
    }

    public function setPasswordHash(?string $passwordHash): void
    {
        $this->passwordHash = $passwordHash;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): void
    {
        $this->roles = $roles;
    }

    /**
     * @return list<string>
     */
    public function getPermissions(): array
    {
        return $this->permissions;
    }

    /**
     * @param list<string> $permissions
     */
    public function setPermissions(array $permissions): void
    {
        $this->permissions = $permissions;
    }

    public function getEmailVerifiedAt(): ?DateTimeImmutable
    {
        return $this->emailVerifiedAt;
    }

    public function setEmailVerifiedAt(?DateTimeImmutable $emailVerifiedAt): void
    {
        $this->emailVerifiedAt = $emailVerifiedAt;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function getAuthIdentifier(): string
    {
        if ($this->id === null) {
            throw new LogicException('User must be persisted before it can be authenticated.');
        }

        return (string) $this->id;
    }

    public function getAuthPassword(): ?string
    {
        return $this->passwordHash;
    }

    public function withPassword(string $passwordHash): static
    {
        $this->passwordHash = $passwordHash;

        return $this;
    }
}
