<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Id;

#[Document]
final class TwoIdDocument
{
    #[Id]
    public string $id;

    #[Id]
    public string $secondId;
}
