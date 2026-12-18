<?php

declare(strict_types=1);

namespace Renesans\Translation;

final class CatalogHelper
{
    /** @var array<string, list<string>> */
    private static array $segmentsCache = [];

    /**
     * @param array<string, mixed> $data
     */
    public static function lookup(array $data, string $key): ?string
    {
        if (isset($data[$key]) && is_string($data[$key])) {
            return $data[$key];
        }

        if (isset(self::$segmentsCache[$key])) {
            $segments = self::$segmentsCache[$key];
        } else {
            $segments = str_contains($key, '.') ? explode('.', $key) : [$key];

            if (count(self::$segmentsCache) < 4096) {
                self::$segmentsCache[$key] = $segments;
            }
        }

        $current = $data;

        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }

            $current = $current[$segment];
        }

        return is_string($current) ? $current : null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function normalize(mixed $data, string $locale): array
    {
        if (!is_array($data)) {
            throw new InvalidCatalogException('Catalog for locale "' . $locale . '" must be an array');
        }

        if ($data !== [] && array_is_list($data)) {
            throw new InvalidCatalogException('Catalog for locale "' . $locale . '" must be a nested map');
        }

        foreach ($data as $key => $value) {
            if (!is_string($key) || $key === '') {
                throw new InvalidCatalogException('Catalog keys for locale "' . $locale . '" must be non-empty strings');
            }

            if (is_string($value)) {
                continue;
            }

            if (is_array($value)) {
                self::normalize($value, $locale . '.' . $key);
                continue;
            }

            throw new InvalidCatalogException(
                'Translation value for locale "' . $locale . '" at key "' . $key . '" must be a string or array',
            );
        }

        return $data;
    }

    public static function assertLocale(string $locale): void
    {
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $locale) !== 1) {
            throw new InvalidCatalogException('Invalid locale: ' . $locale);
        }
    }
}
