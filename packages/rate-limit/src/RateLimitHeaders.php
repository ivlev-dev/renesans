<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Psr\Http\Message\ResponseInterface;

final class RateLimitHeaders
{
    /**
     * @return array<string, string>
     */
    public static function build(RateLimitResult $result, bool $includeLegacy = false): array
    {
        $limit = (string) $result->limit;
        $remaining = (string) $result->remaining;
        $reset = (string) $result->resetAt;
        $headers = [
            'RateLimit-Limit' => $limit,
            'RateLimit-Remaining' => $remaining,
            'RateLimit-Reset' => $reset,
        ];

        if (!$result->allowed) {
            $headers['Retry-After'] = (string) $result->retryAfter;
        }

        if ($includeLegacy) {
            $headers['X-RateLimit-Limit'] = $limit;
            $headers['X-RateLimit-Remaining'] = $remaining;
            $headers['X-RateLimit-Reset'] = $reset;
        }

        return $headers;
    }

    /**
     * @param array<string, string> $headers
     */
    public static function apply(ResponseInterface $response, array $headers): ResponseInterface
    {
        if ($headers === []) {
            return $response;
        }

        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }
}
