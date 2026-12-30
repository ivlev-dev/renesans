<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

final class Symbol
{
    public function __construct(public readonly string $value)
    {
    }
}
