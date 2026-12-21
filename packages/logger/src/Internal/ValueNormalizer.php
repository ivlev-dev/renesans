<?php

declare(strict_types=1);

namespace Renesans\Logger\Internal;

use DateTimeInterface;
use JsonSerializable;
use Stringable;
use Throwable;

final class ValueNormalizer
{
    public const REDACTED = '[REDACTED]';

    private const MAX_DEPTH = 64;

    /**
     * @param array<int, true> $seen
     */
    public static function normalize(mixed $value, array &$seen, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return '[max depth]';
        }

        if ($value instanceof Throwable) {
            return [
                'class' => $value::class,
                'message' => $value->getMessage(),
            ];
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                if (is_string($key) && self::isSensitiveKey($key)) {
                    $result[$key] = self::REDACTED;

                    continue;
                }

                $result[$key] = self::normalize($item, $seen, $depth + 1);
            }

            return $result;
        }

        if (is_object($value)) {
            $id = spl_object_id($value);

            if (isset($seen[$id])) {
                return '[recursion]';
            }

            $seen[$id] = true;

            try {
                if ($value instanceof JsonSerializable) {
                    return self::normalize($value->jsonSerialize(), $seen, $depth + 1);
                }

                if ($value instanceof DateTimeInterface) {
                    return $value->format(DateTimeInterface::ATOM);
                }

                if ($value instanceof Stringable) {
                    try {
                        return (string) $value;
                    } catch (Throwable) {
                        return '[object ' . $value::class . ']';
                    }
                }

                return self::normalize(get_object_vars($value), $seen, $depth + 1);
            } finally {
                unset($seen[$id]);
            }
        }

        if (is_resource($value)) {
            return 'resource(' . get_resource_type($value) . ')';
        }

        return $value;
    }

    public static function encode(mixed $value): string
    {
        $seen = [];
        $normalized = self::normalize($value, $seen);
        $encoded = json_encode(
            $normalized,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );

        if ($encoded === false) {
            return '';
        }

        return $encoded;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $key));

        if ($normalized === '') {
            return false;
        }

        foreach ([
            'password',
            'passwd',
            'passphrase',
            'passcode',
            'secret',
            'token',
            'authorization',
            'cookie',
            'credential',
            'apikey',
            'private_key',
            'privatekey',
            'access_key',
            'accesskey',
            'session_id',
            'sessionid',
            'client_key',
            'signing_key',
            'encryption_key',
            'master_key',
        ] as $sensitive) {
            if (str_contains($normalized, $sensitive)) {
                return true;
            }
        }

        if (in_array($normalized, [
            'pwd',
            'pass',
            'auth',
            'key',
            'jwt',
            'bearer',
            'pin',
            'cvv',
            'cvc',
        ], true)) {
            return true;
        }

        if (preg_match('/(?:^|_)(?:api|access|secret|private|signing|session|master|encryption|auth|hmac|client|app|consumer)_?key(?:$|_)/', $normalized) === 1) {
            return true;
        }

        if (preg_match('/(?:^|_)(?:pwd|pass|auth)(?:$|_)/', $normalized) === 1) {
            return true;
        }

        return false;
    }
}
