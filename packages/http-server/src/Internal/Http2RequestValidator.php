<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Renesans\Http2\Connection\HeaderValidator;
use Renesans\Http2\Exception\HeaderException;
use Renesans\Http2\Server\RequestHead;

final class Http2RequestValidator
{
    public static function validate(RequestHead $head): ?int
    {
        $contentLength = null;

        foreach ($head->headers as [$name, $value]) {
            if ($name === '') {
                throw new HeaderException('Empty header name');
            }

            if ($name[0] === ':') {
                throw new HeaderException('Pseudo-header is not allowed in regular headers: ' . $name);
            }

            if (!HeaderValidator::isValidName($name)) {
                throw new HeaderException('Invalid header name: ' . $name);
            }

            if (!HeaderValidator::isValidValue($value)) {
                throw new HeaderException('Invalid header value');
            }

            if (HeaderValidator::isForbiddenConnectionHeader($name)) {
                throw new HeaderException('Connection-specific header is forbidden: ' . $name);
            }

            if ($name === 'te' && !HeaderValidator::isValidTeValue($value)) {
                throw new HeaderException('TE header may only contain trailers');
            }

            if ($name === 'content-length') {
                $normalized = self::parseContentLength($value);

                if ($contentLength !== null && $contentLength !== $normalized) {
                    throw new HeaderException('Conflicting content-length headers');
                }

                $contentLength = $normalized;
            }
        }

        return $contentLength;
    }

    private static function parseContentLength(string $value): int
    {
        if ($value === '' || !\ctype_digit($value)) {
            throw new HeaderException('Invalid content-length header');
        }

        $digits = \ltrim($value, '0');

        if ($digits === '') {
            return 0;
        }

        $max = (string) \PHP_INT_MAX;
        $length = \strlen($digits);
        $maxLength = \strlen($max);

        if ($length > $maxLength || ($length === $maxLength && \strcmp($digits, $max) > 0)) {
            throw new HeaderException('Content-length header exceeds integer range');
        }

        return (int) $digits;
    }
}
