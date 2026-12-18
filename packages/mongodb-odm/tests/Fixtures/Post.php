<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;
use Renesans\MongoDb\Odm\Attribute\Reference;

#[Document('posts')]
final class Post
{
    #[Id]
    public string $id;

    #[Field]
    public string $title = '';

    #[Reference(targetDocument: User::class, name: 'author_id')]
    public ?User $author = null;
}
