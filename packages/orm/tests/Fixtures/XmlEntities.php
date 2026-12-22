<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests\Fixtures;

use Renesans\Orm\Collection\ArrayCollection;
use Renesans\Orm\Collection\Collection;

class XmlUser
{
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    private string $name = '';

    private ?string $bio = null;

    private int $version = 0;

    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?XmlProfile $profile = null;

    private Collection $posts;

    private Collection $tags;

    public function __construct(string $name = '')
    {
        $this->name = $name;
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

    public function getBio(): ?string
    {
        return $this->bio;
    }

    public function setBio(?string $bio): void
    {
        $this->bio = $bio;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getProfile(): ?XmlProfile
    {
        return $this->profile;
    }

    public function getPosts(): Collection
    {
        return $this->posts;
    }

    public function addPost(XmlPost $post): void
    {
        $this->posts->add($post);
        $post->setAuthor($this);
    }

    public function getTags(): Collection
    {
        return $this->tags;
    }

    public function addTag(XmlTag $tag): void
    {
        $this->tags->add($tag);
    }
}

class XmlProfile
{
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    private string $bio = '';

    private ?XmlUser $user = null;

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

    public function setBio(string $bio): void
    {
        $this->bio = $bio;
    }

    public function getUser(): ?XmlUser
    {
        return $this->user;
    }

    public function setUser(?XmlUser $user): void
    {
        $this->user = $user;
    }
}

class XmlPost
{
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    private string $title = '';

    private ?string $body = null;

    private int $views = 0;

    private int $version = 0;

    private ?XmlUser $author = null;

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

    public function getAuthor(): ?XmlUser
    {
        return $this->author;
    }

    public function setAuthor(?XmlUser $author): void
    {
        $this->author = $author;
    }

    public function getComments(): Collection
    {
        return $this->comments;
    }

    public function addComment(XmlComment $comment): void
    {
        $this->comments->add($comment);
        $comment->setPost($this);
    }
}

class XmlComment
{
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    private string $body = '';

    private ?XmlPost $post = null;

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

    public function setBody(string $body): void
    {
        $this->body = $body;
    }

    public function getPost(): ?XmlPost
    {
        return $this->post;
    }

    public function setPost(?XmlPost $post): void
    {
        $this->post = $post;
    }
}

class XmlTag
{
    /** @phpstan-ignore property.unusedType (ORM hydrates generated ids/relations via reflection) */
    private ?int $id = null;

    private string $label = '';

    private Collection $users;

    public function __construct(string $label = '')
    {
        $this->label = $label;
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

    public function setLabel(string $label): void
    {
        $this->label = $label;
    }

    public function getUsers(): Collection
    {
        return $this->users;
    }
}
