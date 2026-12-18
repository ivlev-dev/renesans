<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

use Renesans\MongoDb\Exception\MongoException;

final class Timestamp
{
    public function __construct(
        public readonly int $timestamp,
        public readonly int $increment,
    ) {
        if ($timestamp < 0 || $timestamp > 0xFFFFFFFF) {
            throw new MongoException('BSON timestamp seconds must be an unsigned 32-bit integer');
        }

        if ($increment < 0 || $increment > 0xFFFFFFFF) {
            throw new MongoException('BSON timestamp increment must be an unsigned 32-bit integer');
        }
    }
}
