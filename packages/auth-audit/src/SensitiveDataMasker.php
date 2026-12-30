<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

final class SensitiveDataMasker
{
    public const string REDACTED = '[REDACTED]';

    private const int MAX_STRING_LENGTH = 4096;

    private const string CONTROL_CHARS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    private const string SENSITIVE_PARAM_PATTERN = '~([?&;](?:[A-Za-z0-9_.-]*?(?:token|secret|password|passwd|pwd|api[_-]?key|credential|authorization|cookie|session(?:[_-]?id)?|otp|totp|recovery[_-]?code|passcode|signature|sig|code)))=([^&#\s]*)~i';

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
            $safeKey = self::sanitizeText($key, 255);

            if (self::isSensitiveKey($safeKey)) {
                $masked[$safeKey] = self::REDACTED;

                continue;
            }

            $masked[$safeKey] = self::maskValue($value);
        }

        return $masked;
    }

    public static function maskString(string $value): string
    {
        $hasAuthScheme = stripos($value, 'bearer') !== false || stripos($value, 'basic') !== false;
        $hasJwt = str_contains($value, 'eyJ');

        if (!$hasAuthScheme && !$hasJwt && !str_contains($value, '?') && !str_contains($value, '&') && !str_contains($value, ';')) {
            return self::sanitizeText($value, self::MAX_STRING_LENGTH);
        }

        if (preg_match('/^(?:bearer|basic)\s+\S+/i', $value) === 1) {
            return self::REDACTED;
        }

        if ($hasJwt && preg_match('/\AeyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*\z/', $value) === 1) {
            return self::REDACTED;
        }

        if (str_contains($value, '?') || str_contains($value, '&') || str_contains($value, ';')) {
            $masked = preg_replace(
                self::SENSITIVE_PARAM_PATTERN,
                '$1=' . self::REDACTED,
                $value,
            );

            if (is_string($masked)) {
                $value = $masked;
            }
        }

        if ($hasAuthScheme) {
            $masked = preg_replace(
                '/(?:bearer|basic)\s+[A-Za-z0-9._~+\/=-]+/i',
                self::REDACTED,
                $value,
            );

            if (is_string($masked)) {
                $value = $masked;
            }
        }

        if ($hasJwt) {
            $masked = preg_replace(
                '/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*\b/',
                self::REDACTED,
                $value,
            );

            if (is_string($masked)) {
                $value = $masked;
            }
        }

        return self::sanitizeText($value, self::MAX_STRING_LENGTH);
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
                $safeKey = is_string($key) ? self::sanitizeText($key, 255) : $key;

                if (is_string($safeKey) && self::isSensitiveKey($safeKey)) {
                    $masked[$safeKey] = self::REDACTED;

                    continue;
                }

                $masked[$safeKey] = self::maskValue($item);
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

    private static function sanitizeText(string $value, int $maxLength): string
    {
        $length = strlen($value);

        if (strcspn($value, self::CONTROL_CHARS) !== $length) {
            $sanitized = preg_replace_callback(
                '/[\x00-\x1F\x7F]/',
                static fn (array $match): string => sprintf('\\x%02X', ord($match[0])),
                $value,
            );

            if (is_string($sanitized)) {
                $value = $sanitized;
                $length = strlen($value);
            }
        }

        if ($length > $maxLength) {
            return substr($value, 0, $maxLength) . '...[truncated]';
        }

        return $value;
    }
}
