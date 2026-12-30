<?php

declare(strict_types=1);

namespace Renesans\MongoDb;

use InvalidArgumentException;

final class MongoClientOptions
{
    public readonly bool $tlsDisableOCSPEndpointCheck;

    public readonly bool $tlsDisableOcspEndpointCheck;

    public readonly bool $tls;

    public function __construct(
        public readonly string $host = '127.0.0.1',
        public readonly int $port = 27017,
        public readonly string $username = '',
        public readonly string $password = '',
        public readonly string $authSource = 'admin',
        public readonly string $defaultDatabase = 'test',
        public readonly float $connectTimeout = 5.0,
        public readonly float $requestTimeout = 30.0,
        public readonly string $appName = 'renesans-mongodb',
        ?bool $tls = null,
        public readonly ?string $tlsCaFile = null,
        public readonly ?string $tlsCertificateKeyFile = null,
        public readonly ?string $tlsCertificateKeyFilePassword = null,
        public readonly bool $tlsAllowInvalidCertificates = false,
        public readonly bool $tlsInsecure = false,
        ?bool $tlsDisableOcspEndpointCheck = null,
        ?bool $tlsDisableOCSPEndpointCheck = null,
        public readonly float $serverSelectionTimeout = 30.0,
        public readonly int $maxConnections = 100,
        public readonly int $maxIdle = 10,
        public readonly float $idleTimeout = 60.0,
        public readonly float $maxLifetime = 0.0,
        public readonly float $acquireTimeout = 5.0,
    ) {
        if (
            $tlsDisableOcspEndpointCheck !== null
            && $tlsDisableOCSPEndpointCheck !== null
            && $tlsDisableOcspEndpointCheck !== $tlsDisableOCSPEndpointCheck
        ) {
            throw new InvalidArgumentException('MongoDB OCSP endpoint check options conflict');
        }

        $ocspDisabled = $tlsDisableOcspEndpointCheck ?? $tlsDisableOCSPEndpointCheck ?? false;
        $this->tlsDisableOcspEndpointCheck = $ocspDisabled;
        $this->tlsDisableOCSPEndpointCheck = $ocspDisabled;

        if (\trim($host) === '') {
            throw new InvalidArgumentException('MongoDB host must not be empty');
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('MongoDB port must be in range 1..65535');
        }

        if (\trim($authSource) === '') {
            throw new InvalidArgumentException('MongoDB auth source must not be empty');
        }

        if (\trim($defaultDatabase) === '') {
            throw new InvalidArgumentException('MongoDB default database must not be empty');
        }

        if (\trim($appName) === '') {
            throw new InvalidArgumentException('MongoDB app name must not be empty');
        }

        self::validateTimeout($connectTimeout, 'Connect timeout');
        self::validateTimeout($requestTimeout, 'Request timeout');
        self::validateTimeout($serverSelectionTimeout, 'Server selection timeout');
        self::validateNonNegative($idleTimeout, 'Idle timeout');
        self::validateNonNegative($maxLifetime, 'Max lifetime');
        self::validateTimeout($acquireTimeout, 'Acquire timeout');

        if ($maxConnections < 1) {
            throw new InvalidArgumentException('MongoDB maxConnections must be at least 1');
        }

        if ($maxIdle < 0) {
            throw new InvalidArgumentException('MongoDB maxIdle must not be negative');
        }
        self::validateOptionalPath($tlsCaFile, 'tlsCAFile');
        self::validateOptionalPath($tlsCertificateKeyFile, 'tlsCertificateKeyFile');

        if (
            $tlsCertificateKeyFilePassword !== null
            && \str_contains($tlsCertificateKeyFilePassword, "\0")
        ) {
            throw new InvalidArgumentException('MongoDB tlsCertificateKeyFilePassword contains a null byte');
        }

        $hasTlsOptions = $tlsCaFile !== null
            || $tlsCertificateKeyFile !== null
            || $tlsCertificateKeyFilePassword !== null
            || $tlsAllowInvalidCertificates
            || $tlsInsecure
            || $ocspDisabled;

        $this->tls = $tls ?? ($hasTlsOptions || !self::isLoopbackHost($this->host));

        if (!$this->tls && $hasTlsOptions) {
            throw new InvalidArgumentException('MongoDB TLS options require tls to be enabled');
        }
    }

    public static function fromUri(string $uri): self
    {
        $trimmed = \trim($uri);

        if ($trimmed === '') {
            throw new InvalidArgumentException('MongoDB URI must not be empty');
        }

        $schemeSeparator = \strpos($trimmed, '://');

        if ($schemeSeparator === false) {
            throw new InvalidArgumentException('Invalid MongoDB URI');
        }

        $scheme = \strtolower(\substr($trimmed, 0, $schemeSeparator));

        if ($scheme === 'mongodb+srv') {
            throw new InvalidArgumentException(
                'MongoDB SRV URIs are not supported; use mongodb:// with an explicit host',
            );
        }

        if ($scheme !== 'mongodb') {
            throw new InvalidArgumentException('Unsupported MongoDB URI scheme');
        }

        $parts = \parse_url($trimmed);

        if (!\is_array($parts)) {
            throw new InvalidArgumentException('Invalid MongoDB URI');
        }

        $host = $parts['host'] ?? null;

        if (!\is_string($host) || $host === '') {
            throw new InvalidArgumentException('MongoDB URI host is required');
        }

        if (\str_contains($host, ',')) {
            throw new InvalidArgumentException('Multiple MongoDB hosts are not supported');
        }

        if (\str_starts_with($host, '[') && \str_ends_with($host, ']')) {
            $host = \substr($host, 1, -1);
        }

        $username = isset($parts['user']) ? \rawurldecode((string) $parts['user']) : '';
        $password = isset($parts['pass']) ? \rawurldecode((string) $parts['pass']) : '';
        $port = $parts['port'] ?? 27017;

        $database = '';

        if (isset($parts['path'])) {
            $rawDatabase = \rawurldecode(\ltrim((string) $parts['path'], '/'));

            if ($rawDatabase !== '') {
                if (\str_contains($rawDatabase, '/')) {
                    throw new InvalidArgumentException('MongoDB URI database path is invalid');
                }

                $database = $rawDatabase;
            }
        }

        $query = self::parseQuery((string) ($parts['query'] ?? ''));
        $tls = \array_key_exists('tls', $query) ? self::parseBool($query['tls'], 'tls') : null;

        if ($tls === null && self::hasAnyKey($query, [
            'tls_ca_file',
            'tls_certificate_key_file',
            'tls_certificate_key_file_password',
            'tls_allow_invalid_certificates',
            'tls_insecure',
            'tls_disable_ocsp_endpoint_check',
        ])) {
            $tls = true;
        }

        if (\array_key_exists('auth_mechanism', $query)) {
            $mechanism = \strtoupper(\trim($query['auth_mechanism']));

            if ($mechanism !== 'SCRAM-SHA-256') {
                throw new InvalidArgumentException(
                    'Unsupported MongoDB authMechanism; only SCRAM-SHA-256 is supported',
                );
            }
        }

        $authSource = \array_key_exists('auth_source', $query)
            ? $query['auth_source']
            : ($database !== '' ? $database : 'admin');
        $defaultDatabase = $database !== '' ? $database : 'test';

        return new self(
            host: $host,
            port: $port,
            username: $username,
            password: $password,
            authSource: $authSource,
            defaultDatabase: $defaultDatabase,
            connectTimeout: self::millisecondsToSeconds($query, 'connect_timeout', 5.0, 'connectTimeoutMS'),
            requestTimeout: self::millisecondsToSeconds($query, 'request_timeout', 30.0, 'socketTimeoutMS'),
            appName: $query['app_name'] ?? 'renesans-mongodb',
            tls: $tls,
            tlsCaFile: $query['tls_ca_file'] ?? null,
            tlsCertificateKeyFile: $query['tls_certificate_key_file'] ?? null,
            tlsCertificateKeyFilePassword: $query['tls_certificate_key_file_password'] ?? null,
            tlsAllowInvalidCertificates: \array_key_exists('tls_allow_invalid_certificates', $query)
                ? self::parseBool($query['tls_allow_invalid_certificates'], 'tlsAllowInvalidCertificates')
                : false,
            tlsInsecure: \array_key_exists('tls_insecure', $query)
                ? self::parseBool($query['tls_insecure'], 'tlsInsecure')
                : false,
            tlsDisableOcspEndpointCheck: \array_key_exists('tls_disable_ocsp_endpoint_check', $query)
                ? self::parseBool($query['tls_disable_ocsp_endpoint_check'], 'tlsDisableOCSPEndpointCheck')
                : false,
            serverSelectionTimeout: self::millisecondsToSeconds(
                $query,
                'server_selection_timeout',
                30.0,
                'serverSelectionTimeoutMS',
            ),
        );
    }

    public static function fromDsn(string $dsn): self
    {
        return self::fromUri($dsn);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $values = \get_object_vars($this);
        $values['password'] = $this->password === '' ? '' : '[redacted]';
        $values['tlsCertificateKeyFilePassword'] = $this->tlsCertificateKeyFilePassword === null
            ? null
            : '[redacted]';

        return $values;
    }

    /**
     * @return array<string, string>
     */
    private static function parseQuery(string $query): array
    {
        if ($query === '') {
            return [];
        }

        $result = [];

        foreach (\explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            $segments = \explode('=', $pair, 2);
            $rawKey = \rawurldecode($segments[0]);
            $key = \strtolower($rawKey);
            $value = \rawurldecode($segments[1] ?? '');
            $canonical = match ($key) {
                'tls', 'ssl' => 'tls',
                'tlscafile', 'tls_ca_file', 'ca' => 'tls_ca_file',
                'tlscertificatekeyfile', 'tls_certificate_key_file' => 'tls_certificate_key_file',
                'tlscertificatekeyfilepassword', 'tls_certificate_key_file_password' =>
                    'tls_certificate_key_file_password',
                'tlsallowinvalidcertificates', 'tls_allow_invalid_certificates' =>
                    'tls_allow_invalid_certificates',
                'tlsinsecure', 'tls_insecure' => 'tls_insecure',
                'tlsdisableocspendpointcheck', 'tls_disable_ocsp_endpoint_check' =>
                    'tls_disable_ocsp_endpoint_check',
                'authsource', 'auth_source' => 'auth_source',
                'authmechanism', 'auth_mechanism' => 'auth_mechanism',
                'serverselectiontimeoutms', 'server_selection_timeout_ms', 'serverselectiontimeout' =>
                    'server_selection_timeout',
                'connecttimeoutms', 'connect_timeout_ms' => 'connect_timeout',
                'sockettimeoutms', 'socket_timeout_ms', 'requesttimeoutms' => 'request_timeout',
                'appname', 'app_name' => 'app_name',
                default => throw new InvalidArgumentException(
                    \sprintf('Unsupported MongoDB URI option "%s"', $rawKey),
                ),
            };

            if (\array_key_exists($canonical, $result) && $result[$canonical] !== $value) {
                throw new InvalidArgumentException(
                    \sprintf('Conflicting MongoDB URI option "%s"', $rawKey),
                );
            }

            $result[$canonical] = $value;
        }

        return $result;
    }

    /**
     * @param array<string, string> $query
     */
    private static function millisecondsToSeconds(
        array $query,
        string $key,
        float $default,
        string $label,
    ): float {
        if (!\array_key_exists($key, $query)) {
            return $default;
        }

        $raw = \trim($query[$key]);

        if (\preg_match('/^[0-9]+$/', $raw) !== 1) {
            throw new InvalidArgumentException(
                \sprintf('MongoDB option "%s" must be a positive integer number of milliseconds', $label),
            );
        }

        $milliseconds = (int) $raw;

        if ($milliseconds < 1) {
            throw new InvalidArgumentException(
                \sprintf('MongoDB option "%s" must be a positive integer number of milliseconds', $label),
            );
        }

        return $milliseconds / 1000.0;
    }

    private static function isLoopbackHost(string $host): bool
    {
        $normalized = \strtolower(\trim($host));

        if ($normalized === '') {
            return false;
        }

        if ($normalized === 'localhost' || \str_ends_with($normalized, '.localhost')) {
            return true;
        }

        $unbracketed = \trim($normalized, '[]');

        if ($unbracketed === '::1' || $unbracketed === '::ffff:127.0.0.1') {
            return true;
        }

        if (\filter_var($unbracketed, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false) {
            return \str_starts_with($unbracketed, '127.');
        }

        return false;
    }

    private static function parseBool(string $value, string $key): bool
    {
        $normalized = \strtolower(\trim($value));

        if (\in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        if (\in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        throw new InvalidArgumentException(\sprintf('MongoDB option "%s" must be a boolean', $key));
    }

    /**
     * @param array<string, string> $query
     * @param list<string> $keys
     */
    private static function hasAnyKey(array $query, array $keys): bool
    {
        foreach ($keys as $key) {
            if (\array_key_exists($key, $query)) {
                return true;
            }
        }

        return false;
    }

    private static function validateOptionalPath(?string $path, string $name): void
    {
        if ($path === null) {
            return;
        }

        if (\trim($path) === '' || \str_contains($path, "\0")) {
            throw new InvalidArgumentException(
                \sprintf('MongoDB %s must be a non-empty file path', $name),
            );
        }
    }

    private static function validateTimeout(float $value, string $name): void
    {
        if (!\is_finite($value) || $value <= 0.0) {
            throw new InvalidArgumentException($name . ' must be a finite positive number');
        }
    }

    private static function validateNonNegative(float $value, string $name): void
    {
        if (!\is_finite($value) || $value < 0.0) {
            throw new InvalidArgumentException($name . ' must be a finite non-negative number');
        }
    }
}
