<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use Renesans\MongoDb\Odm\Attribute\Id;

final class NoDocument
{
    #[Id]
    public string $id;
}
