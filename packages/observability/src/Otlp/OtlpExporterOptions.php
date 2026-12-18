<?php

declare(strict_types=1);

namespace Renesans\Observability\Otlp;

use InvalidArgumentException;

final readonly class OtlpExporterOptions
{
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
    ) {
        $normalizedEndpoint = rtrim(trim($endpoint), '/');

        if ($normalizedEndpoint === '') {
            throw new InvalidArgumentException('OTLP endpoint must not be empty');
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
            if (!is_string($name) || trim($name) === '') {
                throw new InvalidArgumentException('OTLP header name must be a non-empty string');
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
}
