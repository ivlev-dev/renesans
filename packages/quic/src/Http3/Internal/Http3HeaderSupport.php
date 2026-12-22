<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3\Internal;

use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Priority;

/**
 * HTTP/3 header list normalization and RFC 9218 priority extraction.
 *
 * @internal
 */
final class Http3HeaderSupport
{
    /**
     * @param array<string|int, mixed> $headers
     * @return list<array{0: string, 1: string}>
     */
    public static function normalize(array $headers): array
    {
        if ($headers === []) {
            return [];
        }

        $result = [];

        if (\array_is_list($headers)) {
            foreach ($headers as $item) {
                if (!\is_array($item) || !isset($item[0], $item[1]) || !\is_string($item[0]) || !\is_string($item[1])) {
                    throw new Http3Exception('Invalid HTTP/3 header pair');
                }

                $result[] = [$item[0], $item[1]];
            }

            return $result;
        }

        foreach ($headers as $name => $value) {
            if (!\is_string($name)) {
                throw new Http3Exception('HTTP/3 header name must be a string');
            }

            if (\is_array($value)) {
                foreach ($value as $entry) {
                    if (!\is_string($entry)) {
                        throw new Http3Exception('HTTP/3 header value must be a string');
                    }

                    $result[] = [$name, $entry];
                }

                continue;
            }

            if (!\is_string($value)) {
                throw new Http3Exception('HTTP/3 header value must be a string');
            }

            $result[] = [$name, $value];
        }

        return $result;
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     * @return list<array{0: string, 1: string}>
     */
    public static function regular(array $pairs): array
    {
        $regular = [];

        foreach ($pairs as $pair) {
            if (!\str_starts_with($pair[0], ':')) {
                $regular[] = $pair;
            }
        }

        return $regular;
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     */
    public static function priorityFromPairs(array $pairs): ?Http3Priority
    {
        foreach ($pairs as $pair) {
            $name = $pair[0];

            if ($name === 'priority' || (\strlen($name) === 8 && \strcasecmp($name, 'priority') === 0)) {
                return Http3Priority::parse($pair[1]);
            }
        }

        return null;
    }
}
