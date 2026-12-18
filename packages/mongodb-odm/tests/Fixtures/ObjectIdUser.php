<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;

#[Document('object_id_users')]
final class ObjectIdUser
{
    #[Id]
    public ?ObjectId $id = null;

    #[Field]
    public string $name = '';
}
