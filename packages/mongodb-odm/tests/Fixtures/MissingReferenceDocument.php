<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Id;
use Renesans\MongoDb\Odm\Attribute\Reference;

#[Document]
final class MissingReferenceDocument
{
    #[Id]
    public string $id;

    #[Reference(targetDocument: 'App\\Missing\\Target')]
    public ?object $target = null;
}
