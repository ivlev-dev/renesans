<?php

declare(strict_types=1);

namespace Renesans\Http\Cors;

use InvalidArgumentException;

final class CorsOptions
{
    private const string TOKEN_PATTERN = "/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]+$/";

    /** @var list<string> */
    public readonly array $allowedOrigins;

    /** @var list<string> */
    public readonly array $allowedMethods;

    /** @var list<string> */
    public readonly array $allowedHeaders;

    /** @var list<string> */
    public readonly array $exposedHeaders;

    /**
     * @param list<string> $allowedOrigins
     * @param list<string> $allowedMethods
     * @param list<string> $allowedHeaders
     * @param list<string> $exposedHeaders
     */
    public function __construct(
        array $allowedOrigins = ['*'],
        array $allowedMethods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        array $allowedHeaders = ['*'],
        array $exposedHeaders = [],
        public readonly bool $allowCredentials = false,
        public readonly ?int $maxAge = null,
        public readonly bool $preflightEnabled = true,
    ) {
        if ($allowedOrigins === []) {
            throw new InvalidArgumentException('CORS allowedOrigins must not be empty');
        }

        if ($allowedMethods === []) {
            throw new InvalidArgumentException('CORS allowedMethods must not be empty');
        }

        if ($maxAge !== null && $maxAge < 0) {
            throw new InvalidArgumentException('CORS maxAge must be a non-negative integer');
        }

        $origins = [];

        foreach ($allowedOrigins as $origin) {
            $normalized = \strtolower(\rtrim(\trim($origin), '/'));

            if ($normalized === '' || \preg_match('/[\x00-\x20\x7F]/', $normalized) === 1) {
                throw new InvalidArgumentException('Invalid CORS allowed origin: ' . $origin);
            }

            if ($normalized !== '*' && $normalized !== 'null' && !\str_contains($normalized, '://')) {
                throw new InvalidArgumentException('CORS allowed origin must include scheme: ' . $origin);
            }

            $origins[] = $normalized;
        }

        $methods = [];

        foreach ($allowedMethods as $method) {
            $normalized = \strtoupper(\trim($method));

            if ($normalized === '') {
                throw new InvalidArgumentException('CORS allowed method must not be empty');
            }

            if ($normalized !== '*' && \preg_match(self::TOKEN_PATTERN, $normalized) !== 1) {
                throw new InvalidArgumentException('Invalid CORS method: ' . $method);
            }

            if (!\in_array($normalized, $methods, true)) {
                $methods[] = $normalized;
            }
        }

        $headers = self::normalizeHeaderList($allowedHeaders, 'allowedHeaders', false);
        $exposed = self::normalizeHeaderList($exposedHeaders, 'exposedHeaders', true);

        $this->allowedOrigins = \array_values(\array_unique($origins));

        if ($this->allowCredentials && \in_array('*', $this->allowedOrigins, true)) {
            throw new InvalidArgumentException(
                'CORS allowCredentials cannot be combined with wildcard allowedOrigins ["*"]; specify exact origins instead',
            );
        }

        $this->allowedMethods = $methods;
        $this->allowedHeaders = $headers;
        $this->exposedHeaders = $exposed;
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        $mapping = [
            'allowedOrigins' => 'allowedOrigins',
            'allowed_origins' => 'allowedOrigins',
            'allowedMethods' => 'allowedMethods',
            'allowed_methods' => 'allowedMethods',
            'allowedHeaders' => 'allowedHeaders',
            'allowed_headers' => 'allowedHeaders',
            'exposedHeaders' => 'exposedHeaders',
            'exposed_headers' => 'exposedHeaders',
            'allowCredentials' => 'allowCredentials',
            'allow_credentials' => 'allowCredentials',
            'maxAge' => 'maxAge',
            'max_age' => 'maxAge',
            'preflightEnabled' => 'preflightEnabled',
            'preflight_enabled' => 'preflightEnabled',
        ];

        $values = [];
        $defaults = new self();

        foreach ($options as $key => $value) {
            if (!\is_string($key) || !isset($mapping[$key])) {
                throw new InvalidArgumentException('Unknown CORS option: ' . (string) $key);
            }

            $values[$mapping[$key]] = $value;
        }

        $origins = $values['allowedOrigins'] ?? $defaults->allowedOrigins;
        $methods = $values['allowedMethods'] ?? $defaults->allowedMethods;
        $headers = $values['allowedHeaders'] ?? $defaults->allowedHeaders;
        $exposed = $values['exposedHeaders'] ?? $defaults->exposedHeaders;
        $credentials = $values['allowCredentials'] ?? $defaults->allowCredentials;
        $maxAge = $values['maxAge'] ?? $defaults->maxAge;
        $preflight = $values['preflightEnabled'] ?? $defaults->preflightEnabled;

        if (!\is_array($origins) || !\is_array($methods) || !\is_array($headers) || !\is_array($exposed)) {
            throw new InvalidArgumentException('CORS origin/method/header options must be arrays');
        }

        if (!\is_bool($credentials) || !\is_bool($preflight)) {
            throw new InvalidArgumentException('CORS boolean options must be booleans');
        }

        if ($maxAge !== null && !\is_int($maxAge)) {
            throw new InvalidArgumentException('CORS maxAge must be an integer or null');
        }

        /** @var list<string> $originList */
        $originList = \array_values($origins);
        /** @var list<string> $methodList */
        $methodList = \array_values($methods);
        /** @var list<string> $headerList */
        $headerList = \array_values($headers);
        /** @var list<string> $exposedList */
        $exposedList = \array_values($exposed);

        return new self(
            allowedOrigins: $originList,
            allowedMethods: $methodList,
            allowedHeaders: $headerList,
            exposedHeaders: $exposedList,
            allowCredentials: $credentials,
            maxAge: $maxAge,
            preflightEnabled: $preflight,
        );
    }

    /**
     * @param list<string> $headers
     * @return list<string>
     */
    private static function normalizeHeaderList(array $headers, string $name, bool $preserveCase): array
    {
        $result = [];
        $seen = [];

        foreach ($headers as $header) {
            $trimmed = \trim($header);
            $normalized = \strtolower($trimmed);

            if ($normalized === '') {
                throw new InvalidArgumentException('CORS ' . $name . ' must not contain empty values');
            }

            if ($normalized !== '*' && \preg_match(self::TOKEN_PATTERN, $normalized) !== 1) {
                throw new InvalidArgumentException('Invalid CORS header name: ' . $header);
            }

            if (isset($seen[$normalized])) {
                continue;
            }

            $seen[$normalized] = true;
            $result[] = $preserveCase ? $trimmed : $normalized;
        }

        return $result;
    }
}
