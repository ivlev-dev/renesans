<?php

declare(strict_types=1);

namespace Renesans\Dns;

use Renesans\Dns\Exception\FormatException;

final class DnsName
{
    /** @var list<string> */
    private array $labels;

    /** @var list<string>|null */
    private ?array $compressionKeys = null;

    /** @var \ReflectionClass<self>|null */
    private static ?\ReflectionClass $reflection = null;

    public function __construct(string $name)
    {
        if ($name === '' || $name === '.') {
            $this->labels = [];
            return;
        }

        $trimmed = $name;

        if (\str_ends_with($trimmed, '.')) {
            $trimmed = \substr($trimmed, 0, -1);
        }

        if ($trimmed === '') {
            throw new \InvalidArgumentException('Invalid domain name');
        }

        $labels = \explode('.', $trimmed);
        $wireLength = 1;

        foreach ($labels as $label) {
            $length = \strlen($label);

            if ($length < 1 || $length > 63) {
                throw new \InvalidArgumentException('Domain label length must be between 1 and 63 bytes');
            }

            $wireLength += 1 + $length;
        }

        if ($wireLength > 255) {
            throw new \InvalidArgumentException('Domain name exceeds 255 wire bytes');
        }

        $this->labels = $labels;
    }

    public static function fromString(string $name): self
    {
        return new self($name);
    }

    /**
     * @internal
     * @param list<string> $labels
     */
    public static function fromTrustedLabels(array $labels): self
    {
        $reflection = self::$reflection ??= new \ReflectionClass(self::class);
        /** @var self $name */
        $name = $reflection->newInstanceWithoutConstructor();
        $name->labels = $labels;

        return $name;
    }

    /**
     * @internal
     * @return list<string>
     */
    public function compressionKeys(): array
    {
        if ($this->compressionKeys !== null) {
            return $this->compressionKeys;
        }

        $count = \count($this->labels);

        if ($count === 0) {
            return $this->compressionKeys = [];
        }

        $keys = [];
        $suffix = '';

        for ($i = $count - 1; $i >= 0; $i--) {
            $lower = \strtolower($this->labels[$i]);
            $suffix = $suffix === '' ? $lower : $lower . '.' . $suffix;
            $keys[] = $suffix;
        }

        return $this->compressionKeys = \array_reverse($keys);
    }

    /**
     * @return list<string>
     */
    public function getLabels(): array
    {
        return $this->labels;
    }

    public function getName(): string
    {
        return \implode('.', $this->labels);
    }

    public function toString(): string
    {
        return $this->labels === [] ? '.' : $this->getName() . '.';
    }

    public function isRoot(): bool
    {
        return $this->labels === [];
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public function equals(self|string $other): bool
    {
        if (\is_string($other)) {
            try {
                $other = new self($other);
            } catch (\InvalidArgumentException) {
                return false;
            }
        }

        $mine = $this->labels;
        $theirs = $other->labels;

        if ($mine === $theirs) {
            return true;
        }

        if (\count($mine) !== \count($theirs)) {
            return false;
        }

        foreach ($mine as $index => $label) {
            if (\strcasecmp($label, $theirs[$index]) !== 0) {
                return false;
            }
        }

        return true;
    }

    public function toWire(): string
    {
        $wire = '';

        foreach ($this->labels as $label) {
            $wire .= \chr(\strlen($label) & 0xFF) . $label;
        }

        return $wire . "\x00";
    }

    public static function fromWire(string $data, int &$offset, int $maxJumps = 128): self
    {
        $cache = [];

        return self::decodeWire($data, $offset, $maxJumps, $cache);
    }

    /**
     * @internal
     * @param array<int, self> $cache
     */
    public static function fromWireCached(
        string $data,
        int &$offset,
        array &$cache,
        int $maxJumps = 128,
    ): self {
        return self::decodeWire($data, $offset, $maxJumps, $cache);
    }

    /**
     * @param array<int, self> $cache
     */
    private static function decodeWire(
        string $data,
        int &$offset,
        int $maxJumps,
        array &$cache,
    ): self {
        $length = \strlen($data);

        if ($maxJumps < 0) {
            throw new \InvalidArgumentException('Maximum jump count must not be negative');
        }

        $position = $offset;

        if ($position < 0 || $position >= $length) {
            throw new FormatException('Domain name offset is out of bounds');
        }

        $startOffset = $offset;
        $labels = [];
        /** @var array<int, true>|null $visited */
        $visited = null;
        $jumps = 0;
        $pointerSeen = false;
        $wireLength = 1;

        while (true) {
            if ($position >= $length) {
                throw new FormatException('Domain name is truncated');
            }

            $labelLength = \ord($data[$position]);

            if ($labelLength === 0) {
                $position++;

                if (!$pointerSeen) {
                    $offset = $position;
                }

                $name = self::fromTrustedLabels($labels);
                $cache[$startOffset] = $name;

                return $name;
            }

            $kind = $labelLength & 0xC0;

            if ($kind === 0xC0) {
                if ($position + 1 >= $length) {
                    throw new FormatException('Compression pointer is truncated');
                }

                $pointer = (($labelLength & 0x3F) << 8) | \ord($data[$position + 1]);

                if ($pointer >= $length) {
                    throw new FormatException('Compression pointer is out of bounds');
                }

                if (!$pointerSeen) {
                    $offset = $position + 2;
                    $pointerSeen = true;
                }

                if (isset($cache[$pointer])) {
                    if ($jumps + 1 > $maxJumps) {
                        throw new FormatException('Compression pointer depth limit exceeded');
                    }

                    $cached = $cache[$pointer];

                    if ($labels === []) {
                        $cache[$startOffset] = $cached;

                        return $cached;
                    }

                    foreach ($cached->labels as $cachedLabel) {
                        $wireLength += 1 + \strlen($cachedLabel);

                        if ($wireLength > 255) {
                            throw new FormatException('Domain name exceeds 255 wire bytes');
                        }

                        $labels[] = $cachedLabel;
                    }

                    $name = self::fromTrustedLabels($labels);
                    $cache[$startOffset] = $name;

                    return $name;
                }

                if ($visited === null) {
                    $visited = [];
                }

                if (isset($visited[$pointer])) {
                    throw new FormatException('Compression pointer loop detected');
                }

                $visited[$pointer] = true;
                $jumps++;

                if ($jumps > $maxJumps) {
                    throw new FormatException('Compression pointer depth limit exceeded');
                }

                $position = $pointer;
                continue;
            }

            if ($kind !== 0) {
                throw new FormatException('Invalid label length prefix');
            }

            if ($position + 1 + $labelLength > $length) {
                throw new FormatException('Domain label is truncated');
            }

            $label = \substr($data, $position + 1, $labelLength);

            if (\str_contains($label, '.')) {
                throw new FormatException('Domain label contains a dot');
            }

            $wireLength += 1 + $labelLength;

            if ($wireLength > 255) {
                throw new FormatException('Domain name exceeds 255 wire bytes');
            }

            $labels[] = $label;
            $position += 1 + $labelLength;
        }
    }
}
