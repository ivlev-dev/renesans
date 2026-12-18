<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;

#[Document('readonly_docs')]
final class ReadonlyDoc
{
    #[Id]
    public readonly string $id;

    #[Field]
    public readonly string $title;
}
