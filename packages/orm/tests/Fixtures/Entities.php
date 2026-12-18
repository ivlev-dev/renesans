<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests\Fixtures;

use DateTimeImmutable;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\Attribute\ManyToMany;
use Renesans\Orm\Attribute\ManyToOne;
use Renesans\Orm\Attribute\OneToMany;
use Renesans\Orm\Attribute\OneToOne;
use Renesans\Orm\Attribute\Version;
use Renesans\Orm\Collection\ArrayCollection;
use Renesans\Orm\Collection\Collection;

#[Entity(table: 'users')]
class User
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[Column(type: 'string', length: 150, nullable: true)]
    private ?string $email = null;

    #[Column(type: 'int')]
    private int $age = 0;

    #[Column(type: 'bool')]
    private bool $active = true;

    #[Column(type: 'json', nullable: true)]
    private ?array $meta = null;

    #[Column(type: 'datetime', nullable: true)]
    private ?DateTimeImmutable $createdAt = null;

    #[OneToMany(targetEntity: Post::class, mappedBy: 'author', cascade: ['persist'])]
    private Collection $posts;

    #[OneToOne(targetEntity: Profile::class, mappedBy: 'user')]
    private ?Profile $profile = null;

    #[ManyToMany(targetEntity: Tag::class, inversedBy: 'users', cascade: ['persist'])]
    private Collection $tags;

    public function __construct(string $name = '', int $age = 0)
    {
        $this->name = $name;
        $this->age = $age;
        $this->posts = new ArrayCollection();
        $this->tags = new ArrayCollection();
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

    public function getAge(): int
    {
        return $this->age;
    }

    public function setAge(int $age): void
    {
        $this->age = $age;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    public function getMeta(): ?array
    {
        return $this->meta;
    }

    public function setMeta(?array $meta): void
    {
        $this->meta = $meta;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function getPosts(): Collection
    {
        return $this->posts;
    }

    public function addPost(Post $post): void
    {
        $this->posts->add($post);
        $post->setAuthor($this);
    }

    public function getProfile(): ?Profile
    {
        return $this->profile;
    }

    public function getTags(): Collection
    {
        return $this->tags;
    }
}

#[Entity(table: 'posts')]
class Post
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 200)]
    private string $title = '';

    #[Column(type: 'text', nullable: true)]
    private ?string $body = null;

    #[Column(type: 'int')]
    private int $views = 11;

    #[Column(type: 'int')]
    #[Version]
    private int $version = 0;

    #[ManyToOne(targetEntity: User::class, inversedBy: 'posts', nullable: true)]
    private ?User $author = null;

    #[OneToMany(targetEntity: Comment::class, mappedBy: 'post', cascade: ['persist'], orphanRemoval: true, orderBy: ['id' => 'ASC'])]
    private Collection $comments;

    #[ManyToMany(targetEntity: Tag::class, inversedBy: 'posts', cascade: ['persist'])]
    private Collection $tags;

    public function __construct(string $title = '')
    {
        $this->title = $title;
        $this->comments = new ArrayCollection();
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

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    public function setBody(?string $body): void
    {
        $this->body = $body;
    }

    public function getViews(): int
    {
        return $this->views;
    }

    public function setViews(int $views): void
    {
        $this->views = $views;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getAuthor(): ?User
    {
        return $this->author;
    }

    public function setAuthor(?User $author): void
    {
        $this->author = $author;
    }

    public function getComments(): Collection
    {
        return $this->comments;
    }

    public function addComment(Comment $comment): void
    {
        $this->comments->add($comment);
        $comment->setPost($this);
    }

    public function getTags(): Collection
    {
        return $this->tags;
    }
}

#[Entity(table: 'comments')]
class Comment
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 255)]
    private string $body = '';

    #[ManyToOne(targetEntity: Post::class, inversedBy: 'comments', nullable: true)]
    private ?Post $post = null;

    public function __construct(string $body = '')
    {
        $this->body = $body;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getPost(): ?Post
    {
        return $this->post;
    }

    public function setPost(?Post $post): void
    {
        $this->post = $post;
    }
}

#[Entity(table: 'profiles')]
class Profile
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 255)]
    private string $bio = '';

    #[OneToOne(targetEntity: User::class, inversedBy: 'profile')]
    private ?User $user = null;

    public function __construct(string $bio = '')
    {
        $this->bio = $bio;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBio(): string
    {
        return $this->bio;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): void
    {
        $this->user = $user;
    }
}

#[Entity(table: 'tags')]
class Tag
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 50)]
    private string $label = '';

    #[ManyToMany(targetEntity: Post::class, mappedBy: 'tags')]
    private Collection $posts;

    #[ManyToMany(targetEntity: User::class, mappedBy: 'tags')]
    private Collection $users;

    public function __construct(string $label = '')
    {
        $this->label = $label;
        $this->posts = new ArrayCollection();
        $this->users = new ArrayCollection();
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

    public function getUsers(): Collection
    {
        return $this->users;
    }
}

#[Entity(table: 'composite_keys')]
class CompositeKey
{
    #[Column(type: 'string', primary: true, name: 'tenant', length: 50)]
    private string $tenant;

    #[Column(type: 'int', primary: true, name: 'code')]
    private int $code;

    #[Column(type: 'string', length: 100)]
    private string $value = '';

    public function __construct(string $tenant = '', int $code = 0, string $value = '')
    {
        $this->tenant = $tenant;
        $this->code = $code;
        $this->value = $value;
    }

    public function getTenant(): string
    {
        return $this->tenant;
    }

    public function getCode(): int
    {
        return $this->code;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function setValue(string $value): void
    {
        $this->value = $value;
    }
}

#[Entity(table: 'final_entities')]
final class FinalEntity
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string')]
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

#[Entity(table: 'eager_posts')]
class EagerPost
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string')]
    private string $title = '';

    #[OneToMany(targetEntity: EagerComment::class, mappedBy: 'post', cascade: ['persist'], orderBy: ['id' => 'ASC'], fetch: 'eager')]
    private Collection $comments;

    public function __construct(string $title = '')
    {
        $this->title = $title;
        $this->comments = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getComments(): Collection
    {
        return $this->comments;
    }
}

#[Entity(table: 'eager_comments')]
class EagerComment
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string')]
    private string $body = '';

    #[ManyToOne(targetEntity: EagerPost::class, inversedBy: 'comments', nullable: true)]
    private ?EagerPost $post = null;

    public function __construct(string $body = '')
    {
        $this->body = $body;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getPost(): ?EagerPost
    {
        return $this->post;
    }
}

class ParentMapped
{
    #[Column(type: 'string', nullable: true)]
    protected ?string $note = null;

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): void
    {
        $this->note = $note;
    }
}

#[Entity(table: 'child_entities')]
class ChildEntity extends ParentMapped
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string')]
    private string $title = '';

    public function __construct(string $title = '')
    {
        $this->title = $title;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }
}

#[Entity(table: 'orm_driver_check')]
class DriverCheckEntity
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 80)]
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

    public function setName(string $name): void
    {
        $this->name = $name;
    }
}

class NotAnEntity
{
    #[Column(type: 'int', primary: true)]
    private int $id = 1;
}

#[Entity(table: 'no_id_entities')]
class NoIdEntity
{
    #[Column(type: 'string')]
    private string $name = '';
}

#[Entity(table: 'duplicate_column_entities')]
class DuplicateColumnEntity
{
    #[Column(type: 'int', primary: true, name: 'same')]
    private int $id = 0;

    #[Column(type: 'string', name: 'same')]
    private string $name = '';
}

#[Entity(table: 'missing_target_entities')]
class MissingTargetEntity
{
    #[Column(type: 'int', primary: true)]
    private int $id = 0;

    #[ManyToOne(targetEntity: 'No\\Such\\Class')]
    private mixed $target = null;
}

#[Entity(table: 'bad_fetch_entities')]
class BadFetchEntity
{
    #[Column(type: 'int', primary: true)]
    private int $id = 0;

    #[ManyToOne(targetEntity: User::class, fetch: 'sometimes')]
    private ?User $user = null;
}

#[Entity(table: 'bad_mapped_by_entities')]
class BadMappedByEntity
{
    #[Column(type: 'int', primary: true)]
    private int $id = 0;

    #[OneToMany(targetEntity: Comment::class, mappedBy: 'missingProperty')]
    private Collection $comments;

    public function __construct()
    {
        $this->comments = new ArrayCollection();
    }
}

#[Entity(table: 'wrong_mapped_by_target_entities')]
class WrongMappedByTargetEntity
{
    #[Column(type: 'int', primary: true)]
    private int $id = 0;

    #[OneToMany(targetEntity: User::class, mappedBy: 'name')]
    private Collection $users;

    public function __construct()
    {
        $this->users = new ArrayCollection();
    }
}

#[Entity(table: 'two_version_entities')]
class TwoVersionEntity
{
    #[Column(type: 'int', primary: true)]
    private int $id = 0;

    #[Column(type: 'int')]
    #[Version]
    private int $versionA = 0;

    #[Column(type: 'int')]
    #[Version]
    private int $versionB = 0;
}

#[Entity(table: 'generated_composite_entities')]
class GeneratedCompositeEntity
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'int', primary: true)]
    private int $code = 0;
}
