<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

use Renesans\MongoDb\Exception\MongoException;

final class Regex
{
    public function __construct(
        public readonly string $pattern,
        public readonly string $options = '',
    ) {
        if (\str_contains($pattern, "\0") || \str_contains($options, "\0")) {
            throw new MongoException('BSON regex pattern and options must not contain null bytes');
        }
    }
}
