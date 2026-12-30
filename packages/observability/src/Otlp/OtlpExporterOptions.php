<?php

declare(strict_types=1);

namespace Renesans\Observability\Otlp;

use InvalidArgumentException;

final readonly class OtlpExporterOptions
{
    private const string HEADER_NAME_PATTERN = "/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]+$/";

    private const string SENSITIVE_HEADER_PATTERN = '/authorization|api[-_]?key|token|secret|password|auth|cookie/i';

    public string $endpoint;

    /**
     * @var array<string, string>
     */
    public array $headers;

    /**
     * @var array<string, string|int|float|bool>
     */
    public array $resourceAttributes;

    /**
     * @param array<array-key, mixed> $headers
     * @param array<array-key, mixed> $resourceAttributes
     */
    public function __construct(
        string $endpoint = 'http://localhost:4318',
        array $headers = [],
        public float $timeout = 5.0,
        public string $serviceName = 'renesans',
        array $resourceAttributes = [],
        public string $scopeName = 'renesans',
        public ?string $scopeVersion = null,
        public bool $allowInsecureHttp = false,
    ) {
        $normalizedEndpoint = rtrim(trim($endpoint), '/');

        if ($normalizedEndpoint === '') {
            throw new InvalidArgumentException('OTLP endpoint must not be empty');
        }

        $parts = parse_url($normalizedEndpoint);

        if (!is_array($parts)) {
            throw new InvalidArgumentException('Invalid OTLP endpoint');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = $parts['host'] ?? null;

        if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || $host === '') {
            throw new InvalidArgumentException('OTLP endpoint must use http or https with a host');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('OTLP endpoint must not contain credentials');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('OTLP endpoint must not contain a query string or fragment');
        }

        if ($scheme === 'http' && !$allowInsecureHttp && !self::isLoopbackHost($host)) {
            throw new InvalidArgumentException(
                'OTLP endpoint must use HTTPS for non-loopback hosts; set allowInsecureHttp=true explicitly for development',
            );
        }

        if (!is_finite($timeout) || $timeout <= 0.0) {
            throw new InvalidArgumentException('OTLP timeout must be a positive finite number');
        }

        if (trim($serviceName) === '') {
            throw new InvalidArgumentException('OTLP service name must not be empty');
        }

        if (trim($scopeName) === '') {
            throw new InvalidArgumentException('OTLP scope name must not be empty');
        }

        $normalizedHeaders = [];

        foreach ($headers as $name => $value) {
            if (!is_string($name) || preg_match(self::HEADER_NAME_PATTERN, $name) !== 1) {
                throw new InvalidArgumentException('OTLP header name must be a valid HTTP token');
            }

            if (!is_string($value) || strcspn($value, "\r\n") !== strlen($value)) {
                throw new InvalidArgumentException("OTLP header '$name' must be a single-line string");
            }

            $normalizedHeaders[$name] = $value;
        }

        $normalizedAttributes = [];

        foreach ($resourceAttributes as $name => $value) {
            if (!is_string($name) || trim($name) === '') {
                throw new InvalidArgumentException('Resource attribute name must be a non-empty string');
            }

            if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
                throw new InvalidArgumentException("Resource attribute '$name' must be a scalar value");
            }

            $normalizedAttributes[$name] = $value;
        }

        $this->endpoint = $normalizedEndpoint;
        $this->headers = $normalizedHeaders;
        $this->resourceAttributes = $normalizedAttributes;
    }

    public function tracesEndpoint(): string
    {
        if (str_ends_with($this->endpoint, '/v1/traces')) {
            return $this->endpoint;
        }

        return $this->endpoint . '/v1/traces';
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $headers = [];

        foreach ($this->headers as $name => $value) {
            $headers[$name] = preg_match(self::SENSITIVE_HEADER_PATTERN, $name) === 1 ? '[redacted]' : $value;
        }

        return [
            'endpoint' => $this->endpoint,
            'headers' => $headers,
            'timeout' => $this->timeout,
            'serviceName' => $this->serviceName,
            'resourceAttributes' => $this->resourceAttributes,
            'scopeName' => $this->scopeName,
            'scopeVersion' => $this->scopeVersion,
            'allowInsecureHttp' => $this->allowInsecureHttp,
        ];
    }

    private static function isLoopbackHost(string $host): bool
    {
        $normalized = strtolower(trim($host, '[]'));

        if ($normalized === 'localhost' || str_ends_with($normalized, '.localhost')) {
            return true;
        }

        if ($normalized === '::1') {
            return true;
        }

        return filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && str_starts_with($normalized, '127.');
    }
}
