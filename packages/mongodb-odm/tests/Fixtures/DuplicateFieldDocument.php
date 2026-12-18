<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;

#[Document]
final class DuplicateFieldDocument
{
    #[Id]
    public string $id;

    #[Field(name: 'same')]
    public string $first = '';

    #[Field(name: 'same')]
    public string $second = '';
}
