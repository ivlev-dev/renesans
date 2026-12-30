<?php

declare(strict_types=1);

namespace Renesans\Orm\Attribute;

use Attribute;
use Renesans\Orm\Exception\MappingException;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class Column
{
    public const TYPES = [
        'int',
        'bigint',
        'smallint',
        'string',
        'text',
        'bool',
        'float',
        'decimal',
        'datetime',
        'date',
        'json',
        'binary',
        'uuid',
    ];

    public function __construct(
        public readonly string $type,
        public readonly ?string $name = null,
        public readonly bool $primary = false,
        public readonly bool $generated = false,
        public readonly bool $nullable = false,
        public readonly ?int $length = null,
        public readonly ?int $precision = null,
        public readonly ?int $scale = null,
        public readonly mixed $default = null,
        public readonly bool $unique = false,
    ) {
        if (!in_array($type, self::TYPES, true)) {
            throw new MappingException("Invalid column type '$type'");
        }

        if ($name !== null && trim($name) === '') {
            throw new MappingException('Column name must not be empty');
        }

        if ($length !== null && $length < 1) {
            throw new MappingException('Column length must be a positive integer');
        }

        if ($precision !== null && $precision < 1) {
            throw new MappingException('Column precision must be a positive integer');
        }

        if ($scale !== null && $scale < 0) {
            throw new MappingException('Column scale must not be negative');
        }

        if ($precision !== null && $scale !== null && $scale > $precision) {
            throw new MappingException('Column scale must not exceed precision');
        }

        if ($generated && !$primary) {
            throw new MappingException('Generated column must be a primary key');
        }

        if ($generated && !in_array($type, ['int', 'bigint', 'smallint'], true)) {
            throw new MappingException('Generated column must have an integer type');
        }
    }
}
