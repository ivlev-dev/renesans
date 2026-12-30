<?php

declare(strict_types=1);

namespace Renesans\Http\Client;

use Closure;
use InvalidArgumentException;
use Renesans\Http\Client\Internal\HeaderValidator;

final class HttpClientOptions
{
    /** @var list<array{name: string, values: list<string>}> */
    private readonly array $normalizedDefaultHeaders;

    /** @var array<string, array{name: string, values: list<string>}> */
    private readonly array $normalizedDefaultHeaderMap;

    /**
     * Optional connection-time address filter: receives the resolved IP literal
     * (the exact address that will be used for the TCP connect) and returns true
     * to allow it. Returning false or throwing aborts the connection. When set,
     * host names are always resolved and pinned to the validated address.
     *
     * @var (Closure(string): bool)|null
     */
    public readonly ?Closure $addressFilter;

    /** @var list<string> */
    public readonly array $sensitiveHeaders;

    /**
     * @param array<string, string|list<string>> $defaultHeaders
     * @param (callable(string): bool)|null $addressFilter
     * @param array<array-key, mixed>|null $sensitiveHeaders
     */
    public function __construct(
        public readonly float $connectTimeout = 5.0,
        public readonly float $requestTimeout = 30.0,
        public readonly float $idleTimeout = 30.0,
        public readonly int $maxRedirects = 10,
        public readonly bool $followRedirects = true,
        public readonly int $maxHeaderBytes = 65536,
        public readonly int $maxResponseBytes = 16777216,
        public readonly bool $decompress = true,
        public readonly bool $keepAlive = true,
        public readonly int $maxIdleConnectionsPerOrigin = 64,
        public readonly ?string $userAgent = 'Renesans HttpClient/0.1',
        public readonly array $defaultHeaders = [],
        public readonly bool $verifyPeer = true,
        public readonly bool $verifyPeerName = true,
        public readonly bool $allowSelfSigned = false,
        public readonly ?string $caFile = null,
        public readonly ?string $caPath = null,
        public readonly bool $http2 = true,
        public readonly bool $h2c = false,
        public readonly bool $h2cUpgrade = false,
        public readonly bool $bufferRequestBodies = false,
        public readonly int $responseBufferThreshold = 8192,
        public readonly bool $http2Push = false,
        public readonly ?string $acceptEncoding = null,
        public readonly int $maxConnectionsPerOrigin = 64,
        public readonly int $maxConnectionsTotal = 256,
        public readonly float $idleSweepInterval = 10.0,
        public readonly bool $asyncDns = true,
        public readonly ?string $dnsNameserver = null,
        public readonly float $dnsTimeout = 2.0,
        ?callable $addressFilter = null,
        ?array $sensitiveHeaders = null,
    ) {
        $this->addressFilter = $addressFilter === null ? null : Closure::fromCallable($addressFilter);
        $sensitive = $sensitiveHeaders ?? ['Authorization', 'Proxy-Authorization', 'Cookie'];
        $normalizedSensitive = [];

        foreach ($sensitive as $name) {
            if (!is_string($name) || !HeaderValidator::isToken($name)) {
                throw new InvalidArgumentException('Invalid sensitive header name');
            }

            $lower = strtolower($name);

            if (!in_array($lower, $normalizedSensitive, true)) {
                $normalizedSensitive[] = $lower;
            }
        }

        $this->sensitiveHeaders = $normalizedSensitive;

        self::validateTimeout($this->connectTimeout, 'Connect timeout');
        self::validateTimeout($this->requestTimeout, 'Request timeout');
        self::validateTimeout($this->idleTimeout, 'Idle timeout');
        self::validateTimeout($this->idleSweepInterval, 'Idle sweep interval');

        if (($this->dnsTimeout <= 0.0) || !is_finite($this->dnsTimeout)) {
            throw new InvalidArgumentException('DNS timeout must be a positive finite number');
        }

        if ($this->dnsNameserver !== null && trim($this->dnsNameserver) === '') {
            throw new InvalidArgumentException('DNS nameserver must not be empty');
        }

        if ($this->maxConnectionsPerOrigin < 0) {
            throw new InvalidArgumentException('Max connections per origin must not be negative');
        }

        if ($this->maxConnectionsTotal < 0) {
            throw new InvalidArgumentException('Max total connections must not be negative');
        }

        if ($this->maxRedirects < 0) {
            throw new InvalidArgumentException('Max redirects must not be negative');
        }

        if ($this->maxHeaderBytes < 1) {
            throw new InvalidArgumentException('Max header bytes must be at least 1');
        }

        if ($this->maxResponseBytes < 1) {
            throw new InvalidArgumentException('Max response bytes must be at least 1');
        }

        if ($this->maxIdleConnectionsPerOrigin < 0) {
            throw new InvalidArgumentException('Max idle connections per origin must not be negative');
        }

        if ($this->responseBufferThreshold < 0) {
            throw new InvalidArgumentException('Response buffer threshold must not be negative');
        }

        if ($this->userAgent !== null && !HeaderValidator::isValidValue($this->userAgent)) {
            throw new InvalidArgumentException('User-Agent must not contain control characters');
        }

        if ($this->acceptEncoding !== null) {
            self::validateAcceptEncoding($this->acceptEncoding);
        }

        $normalized = [];
        $normalizedMap = [];

        foreach ($this->defaultHeaders as $name => $value) {
            self::validateHeaderName($name);
            self::validateHeaderValue($value, $name);
            $entry = [
                'name' => $name,
                'values' => is_string($value) ? [$value] : $value,
            ];
            $normalized[] = $entry;
            $normalizedMap[strtolower($name)] = $entry;
        }

        $this->normalizedDefaultHeaders = $normalized;
        $this->normalizedDefaultHeaderMap = $normalizedMap;
    }

    /**
     * Returns a copy of the options with automatic redirects disabled.
     */
    public function withRedirectsDisabled(): self
    {
        return new self(
            connectTimeout: $this->connectTimeout,
            requestTimeout: $this->requestTimeout,
            idleTimeout: $this->idleTimeout,
            maxRedirects: 0,
            followRedirects: false,
            maxHeaderBytes: $this->maxHeaderBytes,
            maxResponseBytes: $this->maxResponseBytes,
            decompress: $this->decompress,
            keepAlive: $this->keepAlive,
            maxIdleConnectionsPerOrigin: $this->maxIdleConnectionsPerOrigin,
            userAgent: $this->userAgent,
            defaultHeaders: $this->defaultHeaders,
            verifyPeer: $this->verifyPeer,
            verifyPeerName: $this->verifyPeerName,
            allowSelfSigned: $this->allowSelfSigned,
            caFile: $this->caFile,
            caPath: $this->caPath,
            http2: $this->http2,
            h2c: $this->h2c,
            h2cUpgrade: $this->h2cUpgrade,
            bufferRequestBodies: $this->bufferRequestBodies,
            responseBufferThreshold: $this->responseBufferThreshold,
            http2Push: $this->http2Push,
            acceptEncoding: $this->acceptEncoding,
            maxConnectionsPerOrigin: $this->maxConnectionsPerOrigin,
            maxConnectionsTotal: $this->maxConnectionsTotal,
            idleSweepInterval: $this->idleSweepInterval,
            asyncDns: $this->asyncDns,
            dnsNameserver: $this->dnsNameserver,
            dnsTimeout: $this->dnsTimeout,
            addressFilter: $this->addressFilter,
            sensitiveHeaders: $this->sensitiveHeaders,
        );
    }

    /**
     * Returns a copy of the options with a connection-time address filter.
     *
     * @param (callable(string): bool)|null $addressFilter
     */
    public function withAddressFilter(?callable $addressFilter): self
    {
        return new self(
            connectTimeout: $this->connectTimeout,
            requestTimeout: $this->requestTimeout,
            idleTimeout: $this->idleTimeout,
            maxRedirects: $this->maxRedirects,
            followRedirects: $this->followRedirects,
            maxHeaderBytes: $this->maxHeaderBytes,
            maxResponseBytes: $this->maxResponseBytes,
            decompress: $this->decompress,
            keepAlive: $this->keepAlive,
            maxIdleConnectionsPerOrigin: $this->maxIdleConnectionsPerOrigin,
            userAgent: $this->userAgent,
            defaultHeaders: $this->defaultHeaders,
            verifyPeer: $this->verifyPeer,
            verifyPeerName: $this->verifyPeerName,
            allowSelfSigned: $this->allowSelfSigned,
            caFile: $this->caFile,
            caPath: $this->caPath,
            http2: $this->http2,
            h2c: $this->h2c,
            h2cUpgrade: $this->h2cUpgrade,
            bufferRequestBodies: $this->bufferRequestBodies,
            responseBufferThreshold: $this->responseBufferThreshold,
            http2Push: $this->http2Push,
            acceptEncoding: $this->acceptEncoding,
            maxConnectionsPerOrigin: $this->maxConnectionsPerOrigin,
            maxConnectionsTotal: $this->maxConnectionsTotal,
            idleSweepInterval: $this->idleSweepInterval,
            asyncDns: $this->asyncDns,
            dnsNameserver: $this->dnsNameserver,
            dnsTimeout: $this->dnsTimeout,
            addressFilter: $addressFilter,
            sensitiveHeaders: $this->sensitiveHeaders,
        );
    }

    /**
     * @return list<array{name: string, values: list<string>}>
     */
    public function getNormalizedDefaultHeaders(): array
    {
        return $this->normalizedDefaultHeaders;
    }

    /**
     * @internal
     * @return array<string, array{name: string, values: list<string>}>
     */
    public function getNormalizedDefaultHeaderMap(): array
    {
        return $this->normalizedDefaultHeaderMap;
    }

    private static function validateTimeout(float $value, string $name): void
    {
        if (!is_finite($value) || $value < 0.0) {
            throw new InvalidArgumentException($name . ' must be a finite non-negative number');
        }
    }

    private static function validateHeaderName(mixed $name): void
    {
        if (!is_string($name) || !HeaderValidator::isToken($name)) {
            throw new InvalidArgumentException('Invalid default header name');
        }
    }

    private static function validateHeaderValue(mixed $value, string $name): void
    {
        if (is_string($value)) {
            self::validateHeaderValueString($value, $name);

            return;
        }

        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Default header value must be a string or a list of strings: ' . $name);
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new InvalidArgumentException('Default header value must be a string or a list of strings: ' . $name);
            }

            self::validateHeaderValueString($item, $name);
        }
    }

    private static function validateHeaderValueString(string $value, string $name): void
    {
        if (!HeaderValidator::isValidValue($value)) {
            throw new InvalidArgumentException('Default header value must not contain control characters: ' . $name);
        }
    }

    private static function validateAcceptEncoding(string $value): void
    {
        if (!HeaderValidator::isValidValue($value)) {
            throw new InvalidArgumentException('Accept-Encoding must not contain control characters');
        }

        if ($value === '') {
            return;
        }

        foreach (explode(',', $value) as $part) {
            $part = trim($part, " \t");

            if ($part === '') {
                throw new InvalidArgumentException('Invalid Accept-Encoding value');
            }

            $segments = explode(';', $part);
            $codingSegment = array_shift($segments);
            $coding = trim($codingSegment, " \t");

            if (!HeaderValidator::isToken($coding)) {
                throw new InvalidArgumentException('Invalid Accept-Encoding value');
            }

            foreach ($segments as $segment) {
                $segment = trim($segment, " \t");
                $equals = strpos($segment, '=');

                if ($equals === false) {
                    throw new InvalidArgumentException('Invalid Accept-Encoding value');
                }

                $name = trim(substr($segment, 0, $equals), " \t");
                $parameter = trim(substr($segment, $equals + 1), " \t");

                if (!HeaderValidator::isToken($name) || $parameter === '') {
                    throw new InvalidArgumentException('Invalid Accept-Encoding value');
                }

                if (strtolower($name) === 'q') {
                    if (preg_match('/^(?:0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/', $parameter) !== 1) {
                        throw new InvalidArgumentException('Invalid Accept-Encoding quality value');
                    }
                } elseif (!HeaderValidator::isToken($parameter)) {
                    throw new InvalidArgumentException('Invalid Accept-Encoding value');
                }
            }
        }
    }
}
