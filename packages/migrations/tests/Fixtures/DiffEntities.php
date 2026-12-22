<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests\Fixtures;

use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\Attribute\ManyToMany;
use Renesans\Orm\Collection\ArrayCollection;
use Renesans\Orm\Collection\Collection;

#[Entity(table: 'diff_entities')]
class DiffEntityV1
{
    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }
}

#[Entity(table: 'diff_entities')]
class DiffEntityV2
{
    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private string $name = '';

    #[Column(type: 'string', length: 150, nullable: true)]
    /** @phpstan-ignore property.onlyWritten, property.unusedType (ORM metadata fixture hydrated via reflection) */
    private ?string $email = null;

    #[Column(type: 'bool', default: true)]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private bool $active = true;

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}

#[Entity(table: 'diff_users')]
class DiffUser
{
    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    #[Column(type: 'string', length: 80)]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private string $name = '';

    #[ManyToMany(
        targetEntity: DiffTag::class,
        joinTable: 'diff_users_tags',
        joinColumns: ['diff_user_id'],
        inverseJoinColumns: ['diff_tag_id'],
    )]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private Collection $tags;

    public function __construct(string $name = '')
    {
        $this->name = $name;
        $this->tags = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}

#[Entity(table: 'diff_tags')]
class DiffTag
{
    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    #[Column(type: 'string', length: 50)]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private string $label = '';

    public function __construct(string $label = '')
    {
        $this->label = $label;
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
