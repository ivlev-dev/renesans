<?php

declare(strict_types=1);

namespace Renesans\Testing\Factory;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Deterministic, seedable fake data generator without external dependencies.
 */
final class Fake
{
    private const MASK32 = 0xFFFFFFFF;

    private const FALLBACK_SEED = 0x9E3779B9;

    /** @var list<string> */
    private const FIRST_NAMES = [
        'Alice', 'Bob', 'Carol', 'David', 'Eva', 'Frank', 'Grace', 'Henry',
        'Ivy', 'Jack', 'Kate', 'Liam', 'Mia', 'Noah', 'Olivia', 'Paul',
    ];

    /** @var list<string> */
    private const LAST_NAMES = [
        'Smith', 'Johnson', 'Brown', 'Taylor', 'Miller', 'Wilson', 'Davis', 'Clark',
        'Lewis', 'Walker', 'Hall', 'Young', 'King', 'Wright', 'Scott', 'Green',
    ];

    /** @var list<string> */
    private const WORDS = [
        'alpha', 'bravo', 'charlie', 'delta', 'echo', 'foxtrot', 'golf', 'hotel',
        'india', 'juliet', 'kilo', 'lima', 'mike', 'november', 'oscar', 'papa',
    ];

    private int $state;

    private int $counter = 0;

    public function __construct(?int $seed = null)
    {
        $this->state = self::normalizeSeed($seed ?? random_int(1, 0x7FFFFFFF));
    }

    public static function seeded(?int $seed = null): self
    {
        return new self($seed);
    }

    public function seed(int $seed): self
    {
        $this->state = self::normalizeSeed($seed);
        $this->counter = 0;

        return $this;
    }

    public function int(int $min = 0, int $max = 1000): int
    {
        if ($min > $max) {
            throw new InvalidArgumentException('Fake int range minimum must not exceed maximum');
        }

        if ($min === $max) {
            return $min;
        }

        $range = $max - $min;

        if ($range < 0) {
            throw new InvalidArgumentException('Fake int range is too large');
        }

        if ($range === PHP_INT_MAX) {
            return $min + ($this->nextUint32() & 0x7FFFFFFF);
        }

        return $min + $this->nextBelow($range + 1);
    }

    public function number(int $min = 0, int $max = 1000): int
    {
        return $this->int($min, $max);
    }

    public function intBetween(int $min, int $max): int
    {
        return $this->int($min, $max);
    }

    public function float(float $min = 0.0, float $max = 100.0): float
    {
        if (is_nan($min) || is_nan($max) || is_infinite($min) || is_infinite($max)) {
            throw new InvalidArgumentException('Fake float range must contain finite numbers');
        }

        if ($min > $max) {
            throw new InvalidArgumentException('Fake float range minimum must not exceed maximum');
        }

        if ($min === $max) {
            return $min;
        }

        $fraction = $this->nextUint32() / 4294967296.0;

        return $min + ($fraction * ($max - $min));
    }

    public function bool(int $chance = 50): bool
    {
        if ($chance < 0 || $chance > 100) {
            throw new InvalidArgumentException('Fake bool chance must be between 0 and 100');
        }

        if ($chance === 0) {
            return false;
        }

        if ($chance === 100) {
            return true;
        }

        return ($this->nextUint32() % 100) < $chance;
    }

    public function boolean(int $chance = 50): bool
    {
        return $this->bool($chance);
    }

    public function string(int $length = 12): string
    {
        if ($length < 0) {
            throw new InvalidArgumentException('Fake string length must not be negative');
        }

        if ($length === 0) {
            return '';
        }

        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $maxIndex = strlen($alphabet) - 1;
        $result = '';

        for ($i = 0; $i < $length; $i++) {
            $result .= $alphabet[$this->int(0, $maxIndex)];
        }

        return $result;
    }

    public function word(): string
    {
        return (string) $this->randomElement(self::WORDS);
    }

    public function words(int $count = 3): string
    {
        if ($count < 0) {
            throw new InvalidArgumentException('Fake words count must not be negative');
        }

        if ($count === 0) {
            return '';
        }

        $words = [];

        for ($i = 0; $i < $count; $i++) {
            $words[] = $this->word();
        }

        return implode(' ', $words);
    }

    public function sentence(int $words = 5): string
    {
        $text = $this->words($words);

        if ($text === '') {
            return '';
        }

        return ucfirst($text) . '.';
    }

    public function text(int $length = 100): string
    {
        if ($length < 0) {
            throw new InvalidArgumentException('Fake text length must not be negative');
        }

        if ($length === 0) {
            return '';
        }

        $result = '';

        while (strlen($result) < $length) {
            $part = $this->sentence(4);

            if (strlen($result) + strlen($part) > $length) {
                $part = substr($part, 0, $length - strlen($result));
            }

            $result .= $part;
        }

        return $result;
    }

    public function firstName(): string
    {
        return (string) $this->randomElement(self::FIRST_NAMES);
    }

    public function lastName(): string
    {
        return (string) $this->randomElement(self::LAST_NAMES);
    }

    public function name(): string
    {
        return $this->firstName() . ' ' . $this->lastName();
    }

    public function email(): string
    {
        $this->counter++;
        $first = strtolower((string) preg_replace('/[^A-Za-z]/', '', $this->firstName()));
        $last = strtolower((string) preg_replace('/[^A-Za-z]/', '', $this->lastName()));

        return $first . '.' . $last . $this->counter . '@example.com';
    }

    public function safeEmail(): string
    {
        return $this->email();
    }

    public function date(?int $minTimestamp = null, ?int $maxTimestamp = null): string
    {
        $min = $minTimestamp ?? 946684800;
        $max = $maxTimestamp ?? 1893456000;

        return gmdate('Y-m-d', $this->int($min, $max));
    }

    public function dateTime(?int $minTimestamp = null, ?int $maxTimestamp = null): DateTimeImmutable
    {
        $min = $minTimestamp ?? 946684800;
        $max = $maxTimestamp ?? 1893456000;
        $timestamp = $this->int($min, $max);
        $value = DateTimeImmutable::createFromFormat('U', (string) $timestamp);

        if ($value === false) {
            throw new InvalidArgumentException('Fake date time range is invalid');
        }

        return $value->setTimezone(new DateTimeZone('UTC'));
    }

    public function uuid(): string
    {
        $hex = '';

        for ($i = 0; $i < 4; $i++) {
            $hex .= str_pad(dechex($this->nextUint32()), 8, '0', STR_PAD_LEFT);
        }

        $hex[12] = '4';
        $variant = hexdec($hex[16]);
        $hex[16] = dechex(($variant & 0x3) | 0x8);

        return substr($hex, 0, 8)
            . '-' . substr($hex, 8, 4)
            . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4)
            . '-' . substr($hex, 20, 12);
    }

    /**
     * @param array<array-key, mixed> $elements
     */
    public function randomElement(array $elements): mixed
    {
        if ($elements === []) {
            throw new InvalidArgumentException('Fake randomElement requires a non-empty array');
        }

        $values = array_values($elements);

        return $values[$this->int(0, count($values) - 1)];
    }

    /**
     * @param array<array-key, mixed> $elements
     */
    public function choice(array $elements): mixed
    {
        return $this->randomElement($elements);
    }

    /**
     * @param array<array-key, mixed> $elements
     */
    public function pick(array $elements): mixed
    {
        return $this->randomElement($elements);
    }

    private function nextUint32(): int
    {
        $state = $this->state;
        $state ^= ($state << 13) & self::MASK32;
        $state ^= $state >> 17;
        $state ^= ($state << 5) & self::MASK32;
        $state &= self::MASK32;
        $this->state = $state === 0 ? self::FALLBACK_SEED : $state;

        return $this->state;
    }

    private function nextBelow(int $bound): int
    {
        if ($bound <= 1) {
            return 0;
        }

        if ($bound <= 0x100000000) {
            $limit = intdiv(0x100000000, $bound) * $bound;

            do {
                $value = $this->nextUint32();
            } while ($value >= $limit);

            return $value % $bound;
        }

        $high = $this->nextUint32() & 0x1FFFFF;
        $value = ($high << 32) | $this->nextUint32();

        return $value % $bound;
    }

    private static function normalizeSeed(int $seed): int
    {
        $normalized = $seed & self::MASK32;

        return $normalized === 0 ? self::FALLBACK_SEED : $normalized;
    }
}
