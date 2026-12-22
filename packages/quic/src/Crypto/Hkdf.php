<?php

declare(strict_types=1);

namespace Renesans\Quic\Crypto;

use InvalidArgumentException;

/**
 * HKDF-SHA256 and TLS 1.3 HKDF-Expand-Label (RFC 5869, RFC 8446 Section 7.1).
 */
final class Hkdf
{
    public const int HASH_LENGTH = 32;

    public static function extract(string $salt, string $ikm): string
    {
        return \hash_hmac('sha256', $ikm, $salt, true);
    }

    public static function expand(string $prk, string $info, int $length): string
    {
        if ($length < 0 || $length > 255 * self::HASH_LENGTH) {
            throw new InvalidArgumentException('HKDF output length is out of range');
        }

        if ($length === 0) {
            return '';
        }

        if ($length <= self::HASH_LENGTH) {
            $block = \hash_hmac('sha256', $info . "\x01", $prk, true);

            return $length === self::HASH_LENGTH ? $block : \substr($block, 0, $length);
        }

        $output = '';
        $block = '';
        $counter = 1;

        while (\strlen($output) < $length) {
            $block = \hash_hmac('sha256', $block . $info . \pack('C', $counter), $prk, true);
            $output .= $block;
            $counter++;
        }

        return \substr($output, 0, $length);
    }

    /**
     * Fast path for TLS 1.3 HKDF-Expand-Label with a fixed 32-byte context.
     *
     * @internal Protocol labels and lengths are trusted by the TLS key schedule.
     */
    public static function expandLabelSha256(string $secret, string $label, string $context): string
    {
        static $prefixCache = [];

        $prefix = $prefixCache[$label] ?? null;

        if ($prefix === null) {
            $fullLabel = 'tls13 ' . $label;
            $prefix = \pack('n', self::HASH_LENGTH)
                . \pack('C', \strlen($fullLabel))
                . $fullLabel
                . "\x20";

            if (\count($prefixCache) >= 64) {
                $prefixCache = [];
            }

            $prefixCache[$label] = $prefix;
        }

        return \hash_hmac('sha256', $prefix . $context . "\x01", $secret, true);
    }

    /**
     * Fast path for TLS 1.3 HKDF-Expand-Label with an empty context.
     *
     * @internal Protocol labels and lengths are trusted by the TLS key schedule.
     */
    public static function expandLabelEmpty(string $secret, string $label, int $length): string
    {
        static $infoCache = [];

        $info = $infoCache[$label][$length] ?? null;

        if ($info === null) {
            $fullLabel = 'tls13 ' . $label;
            $info = \pack('n', $length)
                . \pack('C', \strlen($fullLabel))
                . $fullLabel
                . "\x00\x01";

            if (\count($infoCache) >= 64) {
                $infoCache = [];
            }

            $infoCache[$label][$length] = $info;
        }

        $block = \hash_hmac('sha256', $info, $secret, true);

        return $length === self::HASH_LENGTH ? $block : \substr($block, 0, $length);
    }

    public static function expandLabel(string $secret, string $label, string $context, int $length): string
    {
        static $labelCache = [];
        static $prefixCache = [];

        $contextLength = \strlen($context);

        if ($contextLength > 255) {
            throw new InvalidArgumentException('HKDF-Expand-Label label/context too long');
        }

        if ($length < 0 || $length > 255 * self::HASH_LENGTH) {
            throw new InvalidArgumentException('HKDF output length is out of range');
        }

        if ($length === 0) {
            return '';
        }

        $entry = $prefixCache[$label][$length] ?? null;

        if ($entry === null) {
            $labelPart = $labelCache[$label] ?? null;

            if ($labelPart === null) {
                $fullLabel = 'tls13 ' . $label;
                $fullLabelLength = \strlen($fullLabel);

                if ($fullLabelLength > 255) {
                    throw new InvalidArgumentException('HKDF-Expand-Label label/context too long');
                }

                if (\count($labelCache) >= 64) {
                    $labelCache = [];
                }

                $labelPart = $labelCache[$label] = \chr($fullLabelLength) . $fullLabel;
            }

            $prefix = \pack('n', $length) . $labelPart;
            $entry = [$prefix, $prefix . "\x00\x01"];

            if ($length <= 64) {
                if (\count($prefixCache) >= 64) {
                    $prefixCache = [];
                }

                $prefixCache[$label][$length] = $entry;
            }
        }

        if ($context === '') {
            $info = $entry[1];

            if ($length <= self::HASH_LENGTH) {
                $block = \hash_hmac('sha256', $info, $secret, true);

                return $length === self::HASH_LENGTH ? $block : \substr($block, 0, $length);
            }

            return self::expand($secret, $entry[0] . "\x00", $length);
        }

        $info = $entry[0] . \chr($contextLength) . $context . "\x01";

        if ($length <= self::HASH_LENGTH) {
            $block = \hash_hmac('sha256', $info, $secret, true);

            return $length === self::HASH_LENGTH ? $block : \substr($block, 0, $length);
        }

        return self::expand($secret, $entry[0] . \chr($contextLength) . $context, $length);
    }
}
