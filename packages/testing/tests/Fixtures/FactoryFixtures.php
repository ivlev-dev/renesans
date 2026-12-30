<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests\Fixtures;

use DateTimeImmutable;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\Attribute\ManyToMany;
use Renesans\Orm\Attribute\ManyToOne;
use Renesans\Orm\Attribute\OneToMany;
use Renesans\Orm\Collection\ArrayCollection;
use Renesans\Orm\Collection\Collection;
use Renesans\Testing\Factory\Factory;

#[Entity(table: 'factory_users')]
class FactoryUser
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100, name: 'display_name')]
    private string $name = '';

    #[Column(type: 'string', length: 150, unique: true, nullable: true)]
    private ?string $email = null;

    #[Column(type: 'int')]
    private int $age = 0;

    #[Column(type: 'bool')]
    private bool $active = true;

    #[Column(type: 'string', length: 36)]
    private string $uuid = '';

    #[Column(type: 'datetime', nullable: true)]
    private ?DateTimeImmutable $createdAt = null;

    /** @var array<string, mixed>|null */
    #[Column(type: 'json', nullable: true)]
    private ?array $meta = null;

    #[OneToMany(targetEntity: FactoryPost::class, mappedBy: 'author', cascade: ['persist'])]
    private Collection $posts;

    public function __construct(string $name = '', int $age = 0)
    {
        $this->name = $name;
        $this->age = $age;
        $this->posts = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function getAge(): int
    {
        return $this->age;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getMeta(): ?array
    {
        return $this->meta;
    }

    /**
     * @param array<string, mixed>|null $meta
     */
    public function hydrate(?int $id, ?string $email, ?DateTimeImmutable $createdAt, ?array $meta): void
    {
        $this->id = $id;
        $this->email = $email;
        $this->createdAt = $createdAt;
        $this->meta = $meta;
    }

    public function getPosts(): Collection
    {
        return $this->posts;
    }
}

#[Entity(table: 'factory_posts')]
class FactoryPost
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 200)]
    private string $title = '';

    #[Column(type: 'text', nullable: true)]
    private ?string $body = null;

    #[ManyToOne(targetEntity: FactoryUser::class, inversedBy: 'posts', nullable: true)]
    private ?FactoryUser $author = null;

    #[ManyToMany(
        targetEntity: FactoryTag::class,
        inversedBy: 'posts',
        joinTable: 'factory_posts_tags',
        joinColumns: ['factory_post_id'],
        inverseJoinColumns: ['factory_tag_id'],
        cascade: ['persist'],
    )]
    private Collection $tags;

    public function __construct(string $title = '')
    {
        $this->title = $title;
        $this->tags = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    public function getAuthor(): ?FactoryUser
    {
        return $this->author;
    }

    public function getTags(): Collection
    {
        return $this->tags;
    }

    public function hydrate(?int $id, ?string $body, ?FactoryUser $author): void
    {
        $this->id = $id;
        $this->body = $body;
        $this->author = $author;
    }
}

#[Entity(table: 'factory_tags')]
class FactoryTag
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 50)]
    private string $label = '';

    #[ManyToMany(targetEntity: FactoryPost::class, mappedBy: 'tags')]
    private Collection $posts;

    public function __construct(string $label = '')
    {
        $this->label = $label;
        $this->posts = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getPosts(): Collection
    {
        return $this->posts;
    }

    public function hydrate(?int $id): void
    {
        $this->id = $id;
    }
}

#[Entity(table: 'factory_codes')]
class FactoryCode
{
    #[Column(type: 'string', primary: true, length: 20)]
    private string $code = '';

    #[Column(type: 'int')]
    private int $value = 0;

    public function __construct(string $code = '', int $value = 0)
    {
        $this->code = $code;
        $this->value = $value;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getValue(): int
    {
        return $this->value;
    }
}

/**
 * @extends Factory<FactoryUser>
 */
final class FactoryUserFactory extends Factory
{
    protected function entityClass(): string
    {
        return FactoryUser::class;
    }

    protected function definition(): array
    {
        return [
            'name' => $this->fake()->name(),
            'email' => $this->fake()->email(),
            'age' => $this->fake()->int(18, 80),
            'active' => true,
            'uuid' => $this->fake()->uuid(),
        ];
    }
}

/**
 * @extends Factory<FactoryPost>
 */
final class FactoryPostFactory extends Factory
{
    protected function entityClass(): string
    {
        return FactoryPost::class;
    }

    protected function definition(): array
    {
        return [
            'title' => $this->fake()->sentence(3),
        ];
    }
}

/**
 * @extends Factory<FactoryTag>
 */
final class FactoryTagFactory extends Factory
{
    protected function entityClass(): string
    {
        return FactoryTag::class;
    }

    protected function definition(): array
    {
        return [
            'label' => $this->fake()->word(),
        ];
    }
}

/**
 * @extends Factory<FactoryCode>
 */
final class FactoryCodeFactory extends Factory
{
    protected function entityClass(): string
    {
        return FactoryCode::class;
    }
}

#[Entity(table: 'factory_invariants')]
class FactoryInvariant
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $label;

    private string $invariant;

    private string $auto;

    public function __construct(string $label)
    {
        $this->label = $label;
        $this->invariant = 'ctor:' . $label;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getInvariant(): string
    {
        return $this->invariant;
    }

    public function getAuto(): string
    {
        return $this->auto;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function setAuto(string $auto): void
    {
        $this->auto = $auto;
    }
}

/**
 * @extends Factory<FactoryInvariant>
 */
final class FactoryInvariantFactory extends Factory
{
    protected function entityClass(): string
    {
        return FactoryInvariant::class;
    }
}

#[Entity(table: 'factory_required_unmapped')]
class FactoryRequiredUnmapped
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    private string $secret;

    public function __construct(string $secret)
    {
        $this->secret = $secret;
    }

    public function getSecret(): string
    {
        return $this->secret;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }
}

/**
 * @extends Factory<FactoryRequiredUnmapped>
 */
final class FactoryRequiredUnmappedFactory extends Factory
{
    protected function entityClass(): string
    {
        return FactoryRequiredUnmapped::class;
    }
}
