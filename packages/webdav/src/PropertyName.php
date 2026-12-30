<?php

declare(strict_types=1);

namespace Renesans\WebDav;

use InvalidArgumentException;

final readonly class PropertyName
{
    public function __construct(
        public string $namespace,
        public string $name,
    ) {
        if (!self::isValidLocalName($name)) {
            throw new InvalidArgumentException('Property name must be a valid XML local name');
        }

        if (!self::isValidNamespace($namespace)) {
            throw new InvalidArgumentException('Property namespace must be a valid namespace URI');
        }
    }

    public static function isValidLocalName(string $name): bool
    {
        return $name !== ''
            && \str_contains($name, ':') === false
            && \preg_match('/^[\p{L}_][\p{L}\p{N}_.-]*$/uD', $name) === 1;
    }

    public static function isValidNamespace(string $namespace): bool
    {
        if ($namespace === '') {
            return true;
        }

        return \strlen($namespace) <= 1024
            && \preg_match('/^[^\s<>"\'&\\\\\x00-\x1f\x7f]+$/uD', $namespace) === 1;
    }

    public function key(): string
    {
        return $this->namespace . "\0" . $this->name;
    }

    public function equals(self $other): bool
    {
        return $this->namespace === $other->namespace && $this->name === $other->name;
    }
}
