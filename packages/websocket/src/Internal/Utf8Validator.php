<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Internal;

/**
 * Incremental RFC 3629 UTF-8 validator (rejects overlongs, surrogates and code points above U+10FFFF).
 *
 * @internal
 */
final class Utf8Validator
{
    private int $remaining = 0;

    private int $nextMin = 0x80;

    private int $nextMax = 0xBF;

    private static ?string $nonAscii = null;

    public function feed(string $data, bool $final): bool
    {
        $length = \strlen($data);
        $offset = 0;
        $nonAscii = self::nonAscii();

        while ($offset < $length) {
            if ($this->remaining === 0) {
                $ascii = \strcspn($data, $nonAscii, $offset);
                $offset += $ascii;

                if ($offset >= $length) {
                    break;
                }
            }

            $byte = \ord($data[$offset]);
            $offset++;

            if ($this->remaining > 0) {
                if ($byte < $this->nextMin || $byte > $this->nextMax) {
                    return false;
                }

                $this->nextMin = 0x80;
                $this->nextMax = 0xBF;
                $this->remaining--;

                continue;
            }

            if ($byte >= 0xC2 && $byte <= 0xDF) {
                $this->remaining = 1;
                $this->nextMin = 0x80;
                $this->nextMax = 0xBF;
            } elseif ($byte === 0xE0) {
                $this->remaining = 2;
                $this->nextMin = 0xA0;
                $this->nextMax = 0xBF;
            } elseif (($byte >= 0xE1 && $byte <= 0xEC) || $byte === 0xEE || $byte === 0xEF) {
                $this->remaining = 2;
                $this->nextMin = 0x80;
                $this->nextMax = 0xBF;
            } elseif ($byte === 0xED) {
                $this->remaining = 2;
                $this->nextMin = 0x80;
                $this->nextMax = 0x9F;
            } elseif ($byte === 0xF0) {
                $this->remaining = 3;
                $this->nextMin = 0x90;
                $this->nextMax = 0xBF;
            } elseif ($byte >= 0xF1 && $byte <= 0xF3) {
                $this->remaining = 3;
                $this->nextMin = 0x80;
                $this->nextMax = 0xBF;
            } elseif ($byte === 0xF4) {
                $this->remaining = 3;
                $this->nextMin = 0x80;
                $this->nextMax = 0x8F;
            } else {
                return false;
            }
        }

        if ($final && $this->remaining !== 0) {
            return false;
        }

        return true;
    }

    public static function isValid(string $data): bool
    {
        return (new self())->feed($data, true);
    }

    private static function nonAscii(): string
    {
        if (self::$nonAscii === null) {
            $chars = '';

            for ($byte = 0x80; $byte <= 0xFF; $byte++) {
                $chars .= \chr($byte);
            }

            self::$nonAscii = $chars;
        }

        return self::$nonAscii;
    }
}
