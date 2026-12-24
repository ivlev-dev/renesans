<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests\Fixtures;

use DateTimeImmutable;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Embedded;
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
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[Column(type: 'string', length: 150, nullable: true)]
    private ?string $email = null;

    #[Column(type: 'int')]
    private int $age = 0;

    #[Column(type: 'bool')]
    private bool $active = true;

    /**
     * @var array<string, mixed>|null
     */
    #[Column(type: 'json', nullable: true)]
    private ?array $meta = null;

    #[Column(type: 'datetime', nullable: true)]
    private ?DateTimeImmutable $createdAt = null;

    #[OneToMany(targetEntity: Post::class, mappedBy: 'author', cascade: ['persist'])]
    private Collection $posts;

    #[OneToOne(targetEntity: Profile::class, mappedBy: 'user')]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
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
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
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
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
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
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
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
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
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

#[Entity(table: 'delete_nodes')]
class DeleteNode
{
    #[Column(type: 'int', primary: true)]
    private int $id;

    #[Column(type: 'string', length: 50)]
    private string $label = '';

    #[ManyToOne(targetEntity: DeleteNode::class, nullable: true)]
    private ?DeleteNode $parent = null;

    public function __construct(int $id, string $label = '')
    {
        $this->id = $id;
        $this->label = $label;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getParent(): ?DeleteNode
    {
        return $this->parent;
    }

    public function setParent(?DeleteNode $parent): void
    {
        $this->parent = $parent;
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
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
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
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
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
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    #[Column(type: 'string')]
    private string $body = '';

    #[ManyToOne(targetEntity: EagerPost::class, inversedBy: 'comments', nullable: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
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
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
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
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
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

#[Entity(table: 'orm_driver_authors')]
class DriverAuthor
{
    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[OneToMany(targetEntity: DriverNote::class, mappedBy: 'author')]
    private Collection $notes;

    public function __construct(string $name = '')
    {
        $this->name = $name;
        $this->notes = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getNotes(): Collection
    {
        return $this->notes;
    }
}

#[Entity(table: 'orm_driver_notes')]
class DriverNote
{
    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    #[Column(type: 'int')]
    private int $score = 0;

    #[ManyToOne(targetEntity: DriverAuthor::class, inversedBy: 'notes', nullable: true)]
    private ?DriverAuthor $author = null;

    public function __construct(int $score = 0)
    {
        $this->score = $score;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getScore(): int
    {
        return $this->score;
    }

    public function getAuthor(): ?DriverAuthor
    {
        return $this->author;
    }

    public function setAuthor(?DriverAuthor $author): void
    {
        $this->author = $author;
    }
}

class NotAnEntity
{
    #[Column(type: 'int', primary: true)]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private int $id = 1;
}

#[Entity(table: 'no_id_entities')]
class NoIdEntity
{
    #[Column(type: 'string')]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private string $name = '';
}

#[Entity(table: 'duplicate_column_entities')]
class DuplicateColumnEntity
{
    #[Column(type: 'int', primary: true, name: 'same')]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private int $id = 0;

    #[Column(type: 'string', name: 'same')]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private string $name = '';
}

#[Entity(table: 'missing_target_entities')]
class MissingTargetEntity
{
    #[Column(type: 'int', primary: true)]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private int $id = 0;

    #[ManyToOne(targetEntity: 'No\\Such\\Class')]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private mixed $target = null;
}

#[Entity(table: 'bad_fetch_entities')]
class BadFetchEntity
{
    #[Column(type: 'int', primary: true)]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private int $id = 0;

    #[ManyToOne(targetEntity: User::class, fetch: 'sometimes')]
    /** @phpstan-ignore property.onlyWritten, property.unusedType (ORM metadata fixture hydrated via reflection) */
    private ?User $user = null;
}

#[Entity(table: 'bad_mapped_by_entities')]
class BadMappedByEntity
{
    #[Column(type: 'int', primary: true)]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private int $id = 0;

    #[OneToMany(targetEntity: Comment::class, mappedBy: 'missingProperty')]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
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
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private int $id = 0;

    #[OneToMany(targetEntity: User::class, mappedBy: 'name')]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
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
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private int $id = 0;

    #[Column(type: 'int')]
    #[Version]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private int $versionA = 0;

    #[Column(type: 'int')]
    #[Version]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private int $versionB = 0;
}

#[Entity(table: 'generated_composite_entities')]
class GeneratedCompositeEntity
{
    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.onlyWritten, property.unusedType (ORM metadata fixture hydrated via reflection) */
    private ?int $id = null;

    #[Column(type: 'int', primary: true)]
    /** @phpstan-ignore property.onlyWritten (metadata fixture field read via ORM reflection) */
    private int $code = 0;
}

final class GeoPoint
{
    #[Column(type: 'float', nullable: true)]
    private ?float $lat = null;

    #[Column(type: 'float', nullable: true)]
    private ?float $lng = null;

    public function __construct(?float $lat = null, ?float $lng = null)
    {
        $this->lat = $lat;
        $this->lng = $lng;
    }

    public function getLat(): ?float
    {
        return $this->lat;
    }

    public function getLng(): ?float
    {
        return $this->lng;
    }
}

final class Address
{
    #[Column(type: 'string', length: 100)]
    private string $city = '';

    #[Column(type: 'string', length: 20, name: 'postal', nullable: true)]
    private ?string $zip = null;

    #[Embedded(prefix: 'geo')]
    private ?GeoPoint $geo = null;

    public function __construct(string $city = '', ?string $zip = null, ?GeoPoint $geo = null)
    {
        $this->city = $city;
        $this->zip = $zip;
        $this->geo = $geo;
    }

    public function getCity(): string
    {
        return $this->city;
    }

    public function setCity(string $city): void
    {
        $this->city = $city;
    }

    public function getZip(): ?string
    {
        return $this->zip;
    }

    public function setZip(?string $zip): void
    {
        $this->zip = $zip;
    }

    public function getGeo(): ?GeoPoint
    {
        return $this->geo;
    }

    public function setGeo(?GeoPoint $geo): void
    {
        $this->geo = $geo;
    }
}

#[Entity(table: 'contacts')]
class Contact
{
    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[Embedded(prefix: 'home')]
    private ?Address $home = null;

    #[Embedded]
    private ?Address $work = null;

    public function __construct(string $name = '', ?Address $home = null, ?Address $work = null)
    {
        $this->name = $name;
        $this->home = $home;
        $this->work = $work;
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

    public function getHome(): ?Address
    {
        return $this->home;
    }

    public function getWork(): ?Address
    {
        return $this->work;
    }
}

enum RecordStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}

enum RecordPriority: int
{
    case Low = 1;
    case High = 2;
}

#[Entity(table: 'enum_records')]
class EnumRecord
{
    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids via reflection) */
    private ?int $id = null;

    #[Column(type: 'string', length: 20)]
    private RecordStatus $status = RecordStatus::Draft;

    #[Column(type: 'int')]
    private RecordPriority $priority = RecordPriority::Low;

    public function __construct(RecordStatus $status = RecordStatus::Draft, RecordPriority $priority = RecordPriority::Low)
    {
        $this->status = $status;
        $this->priority = $priority;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStatus(): RecordStatus
    {
        return $this->status;
    }

    public function setStatus(RecordStatus $status): void
    {
        $this->status = $status;
    }

    public function getPriority(): RecordPriority
    {
        return $this->priority;
    }

    public function setPriority(RecordPriority $priority): void
    {
        $this->priority = $priority;
    }
}

#[Entity(table: 'eager_articles')]
class EagerArticle
{
    #[Column(type: 'int', primary: true, generated: true)]
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids via reflection) */
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $title = '';

    #[ManyToOne(targetEntity: User::class, nullable: true, fetch: 'eager')]
    private ?User $author = null;

    #[ManyToOne(targetEntity: FinalEntity::class, nullable: true, fetch: 'eager')]
    private ?FinalEntity $reviewer = null;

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

    public function getAuthor(): ?User
    {
        return $this->author;
    }

    public function setAuthor(?User $author): void
    {
        $this->author = $author;
    }

    public function getReviewer(): ?FinalEntity
    {
        return $this->reviewer;
    }

    public function setReviewer(?FinalEntity $reviewer): void
    {
        $this->reviewer = $reviewer;
    }
}
