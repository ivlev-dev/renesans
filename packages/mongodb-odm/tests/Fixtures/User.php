<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use DateTimeImmutable;
use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;
use Renesans\MongoDb\Odm\Attribute\Reference;

#[Document]
final class User
{
    #[Id]
    public string $id;

    #[Field]
    public string $name = '';

    #[Field(name: 'age_years')]
    public int $age = 0;

    #[Field]
    public ?string $email = null;

    #[Field]
    public ?DateTimeImmutable $createdAt = null;

    #[Reference(targetDocument: Profile::class)]
    public ?Profile $profile = null;

    /**
     * @var list<Post>
     */
    #[Reference(targetDocument: Post::class, name: 'post_ids', many: true)]
    public array $posts = [];
}
