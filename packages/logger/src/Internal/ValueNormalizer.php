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

    private const MAX_EXPANDED_VALUES = 4096;

    private const SENSITIVE_KEY_CACHE_LIMIT = 512;

    /** @var array<string, bool> */
    private static array $sensitiveKeyCache = [];

    /**
     * @param array<int, object> $seen
     */
    public static function normalize(mixed $value, array &$seen, int $depth = 0): mixed
    {
        $memo = [];
        $budget = self::MAX_EXPANDED_VALUES;

        return self::normalizeValue($value, $seen, $memo, $depth, $budget);
    }

    public static function encode(mixed $value): string
    {
        $seen = [];
        $memo = [];
        $budget = self::MAX_EXPANDED_VALUES;
        $normalized = self::normalizeValue($value, $seen, $memo, 0, $budget);
        $encoded = json_encode(
            $normalized,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );

        if ($encoded === false) {
            return '';
        }

        return $encoded;
    }

    /**
     * @param array<int, object> $seen
     * @param array<int, array{value: mixed, cost: int}> $memo
     */
    private static function normalizeValue(
        mixed $value,
        array &$seen,
        array &$memo,
        int $depth,
        int &$budget,
    ): mixed {
        if ($depth > self::MAX_DEPTH) {
            return '[max depth]';
        }

        if ($budget <= 0) {
            return '[max items]';
        }

        $budget--;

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

                if (is_scalar($item) || $item === null) {
                    $result[$key] = $item;

                    continue;
                }

                $result[$key] = self::normalizeValue($item, $seen, $memo, $depth + 1, $budget);
            }

            return $result;
        }

        if (is_object($value)) {
            if ($value instanceof DateTimeInterface) {
                return $value->format(DateTimeInterface::ATOM);
            }

            if ($value instanceof Stringable && !$value instanceof JsonSerializable) {
                try {
                    return (string) $value;
                } catch (Throwable) {
                    return '[object ' . $value::class . ']';
                }
            }

            $id = spl_object_id($value);

            if (isset($seen[$id])) {
                return '[recursion]';
            }

            if (isset($memo[$id])) {
                $entry = $memo[$id];

                if ($entry['cost'] <= $budget) {
                    $budget -= $entry['cost'];

                    return $entry['value'];
                }

                return '[max items]';
            }

            $costBefore = $budget;
            $seen[$id] = $value;

            try {
                if ($value instanceof JsonSerializable) {
                    try {
                        $serialized = $value->jsonSerialize();
                        $result = self::normalizeValue($serialized, $seen, $memo, $depth + 1, $budget);
                    } catch (Throwable) {
                        $result = '[object ' . $value::class . ']';
                    }
                } else {
                    $result = self::normalizeValue(get_object_vars($value), $seen, $memo, $depth + 1, $budget);
                }
            } finally {
                unset($seen[$id]);
            }

            $memo[$id] = [
                'value' => $result,
                'cost' => $costBefore - $budget,
            ];

            return $result;
        }

        if (is_resource($value)) {
            return 'resource(' . get_resource_type($value) . ')';
        }

        return $value;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $cached = self::$sensitiveKeyCache[$key] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $result = self::detectSensitiveKey($key);

        if (count(self::$sensitiveKeyCache) >= self::SENSITIVE_KEY_CACHE_LIMIT) {
            self::$sensitiveKeyCache = [];
        }

        self::$sensitiveKeyCache[$key] = $result;

        return $result;
    }

    private static function detectSensitiveKey(string $key): bool
    {
        $spaced = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $key) ?? $key;
        $normalized = preg_replace('/[^A-Za-z0-9]+/', '_', $spaced) ?? $spaced;
        $normalized = strtolower(trim($normalized, '_'));

        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, [
            'password',
            'passwd',
            'passphrase',
            'passcode',
            'secret',
            'token',
            'authorization',
            'cookie',
            'credential',
            'credentials',
            'pwd',
            'pass',
            'auth',
            'jwt',
            'bearer',
            'pin',
            'cvv',
            'cvc',
            'key',
            'sessionid',
            'session_id',
            'apikey',
            'api_key',
            'privatekey',
            'private_key',
            'accesskey',
            'access_key',
            'client_key',
            'signing_key',
            'encryption_key',
            'master_key',
        ], true)) {
            return true;
        }

        foreach (explode('_', $normalized) as $segment) {
            if (in_array($segment, [
                'password',
                'passwd',
                'passphrase',
                'passcode',
                'secret',
                'token',
                'authorization',
                'cookie',
                'credential',
                'credentials',
                'pwd',
                'pass',
                'auth',
                'jwt',
                'bearer',
                'pin',
                'cvv',
                'cvc',
            ], true)) {
                return true;
            }
        }

        return preg_match(
            '/(?:^|_)(?:api|access|secret|private|signing|session|master|encryption|auth|hmac|client|app|consumer)_?key(?:_|$)/',
            $normalized,
        ) === 1;
    }
}
