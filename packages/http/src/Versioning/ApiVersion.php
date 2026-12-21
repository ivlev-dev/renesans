<?php

declare(strict_types=1);

namespace Renesans\Http\Versioning;

use InvalidArgumentException;
use JsonSerializable;
use Stringable;

final readonly class ApiVersion implements JsonSerializable, Stringable
{
    public function __construct(
        public int $major,
        public int $minor = 0,
        public int $patch = 0,
    ) {
        if ($major < 0 || $minor < 0 || $patch < 0) {
            throw new InvalidArgumentException('API version components must not be negative');
        }
    }

    public static function parse(string $version): self
    {
        $trimmed = trim($version);

        if ($trimmed === '') {
            throw new InvalidArgumentException('API version must not be empty');
        }

        if (preg_match('/^[vV]?(\d+)(?:\.(\d+))?(?:\.(\d+))?$/D', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid API version format: "' . $version . '"');
        }

        $major = (int) $matches[1];
        $minor = isset($matches[2]) ? (int) $matches[2] : 0;
        $patch = isset($matches[3]) ? (int) $matches[3] : 0;

        return new self($major, $minor, $patch);
    }

    public static function tryParse(string $version): ?self
    {
        try {
            return self::parse($version);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function compareTo(self $other): int
    {
        return [$this->major, $this->minor, $this->patch]
            <=> [$other->major, $other->minor, $other->patch];
    }

    public function equals(self $other): bool
    {
        return $this->compareTo($other) === 0;
    }

    public function isGreaterThan(self $other): bool
    {
        return $this->compareTo($other) > 0;
    }

    public function isLessThan(self $other): bool
    {
        return $this->compareTo($other) < 0;
    }

    public function isAtLeast(self $other): bool
    {
        return $this->compareTo($other) >= 0;
    }

    public function toString(): string
    {
        return $this->major . '.' . $this->minor . '.' . $this->patch;
    }

    public function toShortString(): string
    {
        if ($this->minor === 0 && $this->patch === 0) {
            return (string) $this->major;
        }

        return $this->toString();
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public function jsonSerialize(): string
    {
        return $this->toString();
    }
}
