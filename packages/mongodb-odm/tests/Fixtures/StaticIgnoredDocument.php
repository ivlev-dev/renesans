<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;

#[Document('static_ignored')]
final class StaticIgnoredDocument
{
    #[Id]
    public string $id;

    #[Field]
    public static string $counter = 'ignored';

    #[Field]
    public string $name = '';

    public string $unmapped = 'ignored';
}
