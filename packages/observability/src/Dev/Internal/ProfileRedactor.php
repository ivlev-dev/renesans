<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev\Internal;

/**
 * Masks secrets in profiler config, log context and URLs.
 *
 * @internal
 */
final class ProfileRedactor
{
    public const string REDACTED = '[REDACTED]';

    private const string SENSITIVE_KEY_PATTERN = '/(pass(word)?|secret|token|key|auth|cookie|session|signature|credential|dsn|private)/i';

    private const int MAX_DEPTH = 6;

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    public static function maskConfig(array $config, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [self::REDACTED];
        }

        $masked = [];

        foreach ($config as $key => $value) {
            $keyName = (string) $key;

            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $masked[$key] = self::REDACTED;
                continue;
            }

            if (is_array($value)) {
                $masked[$key] = self::maskConfig($value, $depth + 1);
                continue;
            }

            $masked[$key] = self::safeScalar($value);
        }

        return $masked;
    }

    /**
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    public static function maskContext(array $context, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [self::REDACTED];
        }

        $masked = [];

        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $masked[$key] = self::REDACTED;
                continue;
            }

            if (is_array($value)) {
                $masked[$key] = self::maskContext($value, $depth + 1);
                continue;
            }

            $masked[$key] = self::safeScalar($value);
        }

        return $masked;
    }

    public static function sanitizeUrl(string $url): string
    {
        $url = preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@]+@#i', '$1' . self::REDACTED . '@', $url) ?? $url;
        $length = strcspn($url, '?#');

        return $length < strlen($url) ? substr($url, 0, $length) : $url;
    }

    public static function redactString(string $value): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) === 1) {
            $value = self::sanitizeUrl($value);
        }

        $value = preg_replace(
            '/(^|[?&\s])((?:access_token|refresh_token|token|password|passwd|secret|api_key|apikey|key|auth|signature|session|code|email)=)[^&#\s"\'<>]+/i',
            '$1$2' . self::REDACTED,
            $value,
        ) ?? $value;
        $value = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i', '$1 ' . self::REDACTED, $value) ?? $value;
        $value = preg_replace(
            '#(/(?:reset|verify|confirm|invite|password|token|auth|magic)[^/\s]*/)[A-Za-z0-9._~-]{6,}#i',
            '$1' . self::REDACTED,
            $value,
        ) ?? $value;
        $value = preg_replace('/\b[A-Za-z0-9_-]{32,}\b/', self::REDACTED, $value) ?? $value;

        return $value;
    }

    public static function truncate(string $value, int $maxLength = 2000): string
    {
        if (strlen($value) <= $maxLength) {
            return $value;
        }

        return substr($value, 0, $maxLength) . '...';
    }

    private static function safeScalar(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::truncate(self::redactString($value));
        }

        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }

        if (is_object($value)) {
            return '[' . $value::class . ']';
        }

        if (is_resource($value)) {
            return '[resource:' . get_resource_type($value) . ']';
        }

        return '[' . get_debug_type($value) . ']';
    }
}
