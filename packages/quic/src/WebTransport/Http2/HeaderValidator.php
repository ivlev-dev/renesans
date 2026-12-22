<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

/**
 * Strict HTTP/2 header field validation following RFC 9113 section 8.2.1.
 *
 * @internal
 */
final class HeaderValidator
{
    public static function isValidName(string $name): bool
    {
        if ($name === '') {
            return false;
        }

        if ($name[0] === ':') {
            $name = \substr($name, 1);

            if ($name === '') {
                return false;
            }
        }

        return \preg_match('/^[a-z0-9!#$%&\'*+\-.^_`|~]+$/', $name) === 1;
    }

    public static function isValidValue(string $value): bool
    {
        $length = \strlen($value);

        if ($length === 0) {
            return true;
        }

        $first = $value[0];
        $last = $value[$length - 1];

        if ($first === ' ' || $first === "\t" || $last === ' ' || $last === "\t") {
            return false;
        }

        return \preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) !== 1;
    }
}
