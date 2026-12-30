<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Http2\Connection\HeaderValidator as SharedHeaderValidator;
use Renesans\Quic\Http3\Http3Exception;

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

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public static function validateResponseHeaders(array $headers): void
    {
        $error = SharedHeaderValidator::validateHeaderList($headers, false, true, false, false);

        if ($error !== null) {
            throw new Http3Exception('Invalid HTTP/2 response headers: ' . $error);
        }
    }
}
