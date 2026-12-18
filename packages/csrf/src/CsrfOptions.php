<?php

declare(strict_types=1);

namespace Renesans\Csrf;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

final readonly class CsrfOptions
{
    private const string HEADER_PATTERN = "/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]+$/";

    private const string METHOD_PATTERN = '/^[A-Z]+$/';

    /**
     * @param list<string> $protectedMethods
     * @param list<string> $exceptPaths
     * @param (\Closure(ServerRequestInterface): bool)|null $skipWhen
     */
    public function __construct(
        public string $headerName = 'X-CSRF-Token',
        public string $fieldName = '_token',
        public array $protectedMethods = ['POST', 'PUT', 'PATCH', 'DELETE'],
        public array $exceptPaths = [],
        public ?\Closure $skipWhen = null,
        public bool $acceptJsonToken = false,
        public int $failureStatusCode = 403,
        public string $failureMessage = 'Invalid CSRF token',
    ) {
        if (preg_match(self::HEADER_PATTERN, $headerName) !== 1) {
            throw new InvalidArgumentException('Invalid CSRF header name');
        }

        if ($fieldName === '' || str_contains($fieldName, "\0")) {
            throw new InvalidArgumentException('Invalid CSRF field name');
        }

        if ($protectedMethods === []) {
            throw new InvalidArgumentException('Protected methods must not be empty');
        }

        $seenMethods = [];

        foreach ($protectedMethods as $method) {
            if (preg_match(self::METHOD_PATTERN, $method) !== 1) {
                throw new InvalidArgumentException('Protected methods must be uppercase HTTP method tokens');
            }

            if (isset($seenMethods[$method])) {
                throw new InvalidArgumentException('Protected methods must be unique');
            }

            $seenMethods[$method] = true;
        }

        foreach ($exceptPaths as $pattern) {
            if ($pattern === '' || str_contains($pattern, "\0")) {
                throw new InvalidArgumentException('Invalid CSRF except path pattern');
            }

            if ($pattern !== '*' && $pattern[0] !== '/') {
                throw new InvalidArgumentException('CSRF except path pattern must start with "/" or be "*"');
            }
        }

        if ($failureStatusCode < 400 || $failureStatusCode > 599) {
            throw new InvalidArgumentException('CSRF failure status code must be between 400 and 599');
        }

        if ($failureMessage === '') {
            throw new InvalidArgumentException('CSRF failure message must not be empty');
        }
    }

    public static function default(): self
    {
        return new self();
    }
}
