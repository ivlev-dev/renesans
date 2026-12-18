<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;

#[Document('child_documents')]
final class ChildDocument extends BaseDocument
{
    #[Field]
    public string $childField = '';
}
