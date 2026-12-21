<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

final class SensitiveDataMasker
{
    public const string REDACTED = '[REDACTED]';

    /**
     * @var list<string>
     */
    private const array SENSITIVE_KEY_FRAGMENTS = [
        'password',
        'passwd',
        'pwd',
        'secret',
        'token',
        'authorization',
        'cookie',
        'api_key',
        'apikey',
        'api-key',
        'credential',
        'private_key',
        'privatekey',
        'session_id',
        'sessionid',
        'otp',
        'totp',
        'recovery_code',
        'passcode',
    ];

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public static function maskMetadata(array $metadata): array
    {
        $masked = [];

        foreach ($metadata as $key => $value) {
            if (self::isSensitiveKey($key)) {
                $masked[$key] = self::REDACTED;

                continue;
            }

            $masked[$key] = self::maskValue($value);
        }

        return $masked;
    }

    public static function maskString(string $value): string
    {
        if (preg_match('/^(?:bearer|basic)\s+\S+/i', $value) === 1) {
            return self::REDACTED;
        }

        if (preg_match('/\AeyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*\z/', $value) === 1) {
            return self::REDACTED;
        }

        return $value;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        if (
            $normalized === 'token_id'
            || str_ends_with($normalized, '_token_id')
            || str_ends_with($normalized, '-token_id')
            || in_array($normalized, ['credential_id', 'user_id', 'actor_id', 'request_id'], true)
        ) {
            return false;
        }

        if ($normalized === 'code' || str_ends_with($normalized, '_code') || str_ends_with($normalized, '-code')) {
            return true;
        }

        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (str_contains($normalized, $fragment)) {
                return true;
            }
        }

        return false;
    }

    private static function maskValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $masked = [];

            foreach ($value as $key => $item) {
                if (is_string($key) && self::isSensitiveKey($key)) {
                    $masked[$key] = self::REDACTED;

                    continue;
                }

                $masked[$key] = self::maskValue($item);
            }

            return $masked;
        }

        if (is_string($value)) {
            return self::maskString($value);
        }

        if (is_object($value)) {
            return '[object ' . $value::class . ']';
        }

        if (is_resource($value)) {
            return '[resource ' . get_resource_type($value) . ']';
        }

        return $value;
    }
}
