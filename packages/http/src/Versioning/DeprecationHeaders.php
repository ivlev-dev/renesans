<?php

declare(strict_types=1);

namespace Renesans\Http\Versioning;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;

/**
 * Helper for applying deprecation headers to an individual response.
 */
final class DeprecationHeaders
{
    /**
     * @param ApiDeprecation|array<string, mixed> $deprecation
     */
    public static function apply(
        ResponseInterface $response,
        ApiDeprecation|array $deprecation,
        string $subject = 'This API endpoint',
    ): ResponseInterface {
        $headers = self::headers($deprecation, $subject);

        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    /**
     * @param ApiDeprecation|array<string, mixed> $deprecation
     * @return array<string, string>
     */
    public static function headers(
        ApiDeprecation|array $deprecation,
        string $subject = 'This API endpoint',
    ): array {
        if (is_array($deprecation)) {
            $deprecation = ApiDeprecation::fromArray($deprecation);
        }

        return $deprecation->headers($subject);
    }

    /**
     * @param ApiDeprecation|array<string, mixed> $deprecation
     */
    public static function forVersion(
        ResponseInterface $response,
        string $version,
        ApiDeprecation|array $deprecation,
    ): ResponseInterface {
        if (trim($version) === '') {
            throw new InvalidArgumentException('API version subject must not be empty');
        }

        return self::apply($response, $deprecation, 'API version ' . $version);
    }
}
