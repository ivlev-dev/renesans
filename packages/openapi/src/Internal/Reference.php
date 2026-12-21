<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

/**
 * Resolves local JSON Pointer references ("#/components/...") inside an
 * OpenAPI document.
 *
 * @internal
 */
final class Reference
{
    public const int MAX_CHAIN = 32;

    /**
     * @param array<string, mixed> $document
     */
    public static function resolvePointer(array $document, string $ref): mixed
    {
        if (!str_starts_with($ref, '#/')) {
            return null;
        }

        $segments = explode('/', substr($ref, 2));
        $current = $document;

        foreach ($segments as $segment) {
            $decoded = str_contains($segment, '~')
                ? str_replace(['~1', '~0'], ['/', '~'], $segment)
                : $segment;

            if (!is_array($current) || !array_key_exists($decoded, $current)) {
                return null;
            }

            $current = $current[$decoded];
        }

        return $current;
    }

    /**
     * Resolves a chain of local $ref objects to the final node.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    public static function resolveArray(array $document, array $node): array
    {
        $current = $node;
        $seen = [];

        for ($depth = 0; $depth < self::MAX_CHAIN; $depth++) {
            $ref = $current['$ref'] ?? null;

            if (!is_string($ref)) {
                return $current;
            }

            if (isset($seen[$ref])) {
                return $current;
            }

            $seen[$ref] = true;
            $resolved = self::resolvePointer($document, $ref);

            if (!is_array($resolved)) {
                return $current;
            }

            /** @var array<string, mixed> $resolved */
            $current = $resolved;
        }

        return $current;
    }
}
