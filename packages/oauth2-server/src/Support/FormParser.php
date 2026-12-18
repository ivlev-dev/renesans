<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Support;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;

final class FormParser
{
    /**
     * @return array<string, string>
     */
    public static function parseBody(ServerRequestInterface $request): array
    {
        if (strcasecmp($request->getMethod(), 'POST') !== 0) {
            throw new InvalidRequestException('HTTP method must be POST');
        }

        $contentType = $request->getHeaderLine('Content-Type');
        $semicolon = strpos($contentType, ';');
        $mediaType = strtolower(trim($semicolon === false ? $contentType : substr($contentType, 0, $semicolon)));

        if ($mediaType !== '' && $mediaType !== 'application/x-www-form-urlencoded') {
            throw new InvalidRequestException('Content-Type must be application/x-www-form-urlencoded');
        }

        $parsed = $request->getParsedBody();

        if (is_array($parsed)) {
            return self::normalize($parsed);
        }

        $raw = (string) $request->getBody();

        if ($raw === '') {
            return [];
        }

        $params = [];
        parse_str($raw, $params);

        return self::normalize($params);
    }

    /**
     * @return array<string, string>
     */
    public static function parseQuery(ServerRequestInterface $request): array
    {
        return self::normalize($request->getQueryParams());
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<string, string>
     */
    private static function normalize(array $params): array
    {
        if ($params === []) {
            return [];
        }

        $normalized = [];

        foreach ($params as $key => $value) {
            if (!is_string($value)) {
                throw new InvalidRequestException(sprintf('Parameter "%s" must be a single string value', (string) $key));
            }

            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }
}
