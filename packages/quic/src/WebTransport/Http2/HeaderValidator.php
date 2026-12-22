<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Http2\Connection\HeaderValidator as SharedHeaderValidator;

/**
 * Strict HTTP/2 header field validation following RFC 9113 section 8.2.1.
 *
 * @internal
 */
final class HeaderValidator
{
    public static function isValidName(string $name): bool
    {
        return SharedHeaderValidator::isValidName($name);
    }

    public static function isValidValue(string $value): bool
    {
        return SharedHeaderValidator::isValidValue($value);
    }
}
