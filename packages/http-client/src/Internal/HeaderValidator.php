<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

final class HeaderValidator
{
    private const string TOKEN_CHARS = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    private const string INVALID_VALUE_CHARS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    private const string INVALID_TARGET_CHARS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x20\x7F";

    public static function isToken(string $value): bool
    {
        return $value !== '' && strspn($value, self::TOKEN_CHARS) === strlen($value);
    }

    public static function isValidValue(string $value): bool
    {
        return strcspn($value, self::INVALID_VALUE_CHARS) === strlen($value);
    }

    public static function isValidRequestTarget(string $target): bool
    {
        return strcspn($target, self::INVALID_TARGET_CHARS) === strlen($target);
    }
}
