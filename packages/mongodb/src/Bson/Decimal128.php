<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

use Renesans\MongoDb\Exception\MongoException;

final class Decimal128
{
    public function __construct(public readonly string $value)
    {
        if (strlen($value) !== 16) {
            throw new MongoException('BSON Decimal128 value must be exactly 16 bytes');
        }
    }
}
