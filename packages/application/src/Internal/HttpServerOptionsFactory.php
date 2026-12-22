<?php

declare(strict_types=1);

namespace Renesans\Application\Internal;

use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\Application\Exception\ApplicationException;
use Renesans\Http\Compression\CompressionOptions;
use Renesans\Http\HttpServerOptions;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;

/**
 * Builds validated HttpServerOptions and ServerOptions from application configuration.
 *
 * @internal
 */
final class HttpServerOptionsFactory
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function buildOptions(): HttpServerOptions
    {
        $raw = $this->app->config('http.options', []);

        if ($raw === null) {
            $raw = [];
        }

        if ($raw instanceof HttpServerOptions) {
            return $raw;
        }

        if (!is_array($raw)) {
            throw new ApplicationException("Configuration 'http.options' must be an array");
        }

        $defaults = new HttpServerOptions();
        $values = [
            'maxRequestLineBytes' => $defaults->maxRequestLineBytes,
            'maxHeaderBytes' => $defaults->maxHeaderBytes,
            'maxHeaderCount' => $defaults->maxHeaderCount,
            'maxBodyBytes' => $defaults->maxBodyBytes,
            'keepAliveTimeout' => $defaults->keepAliveTimeout,
            'readChunkSize' => $defaults->readChunkSize,
            'includeDateHeader' => $defaults->includeDateHeader,
            'http2Enabled' => $defaults->http2Enabled,
            'http2MaxConcurrentStreams' => $defaults->http2MaxConcurrentStreams,
            'http2MaxFrameSize' => $defaults->http2MaxFrameSize,
            'http2InitialWindowSize' => $defaults->http2InitialWindowSize,
            'compression' => $defaults->compression,
            'requestHeaderTimeout' => $defaults->requestHeaderTimeout,
            'requestBodyTimeout' => $defaults->requestBodyTimeout,
            'maxLeadingEmptyLines' => $defaults->maxLeadingEmptyLines,
        ];

        $mapping = [
            'max_request_line_bytes' => ['maxRequestLineBytes', 'int'],
            'max_header_bytes' => ['maxHeaderBytes', 'int'],
            'max_header_count' => ['maxHeaderCount', 'int'],
            'max_body_bytes' => ['maxBodyBytes', 'int'],
            'keep_alive_timeout' => ['keepAliveTimeout', 'float'],
            'read_chunk_size' => ['readChunkSize', 'int'],
            'include_date_header' => ['includeDateHeader', 'bool'],
            'http2_enabled' => ['http2Enabled', 'bool'],
            'http2_max_concurrent_streams' => ['http2MaxConcurrentStreams', 'int'],
            'http2_max_frame_size' => ['http2MaxFrameSize', 'int'],
            'http2_initial_window_size' => ['http2InitialWindowSize', 'int'],
            'request_header_timeout' => ['requestHeaderTimeout', 'float'],
            'request_body_timeout' => ['requestBodyTimeout', 'float'],
            'max_leading_empty_lines' => ['maxLeadingEmptyLines', 'int'],
        ];

        foreach ($raw as $key => $value) {
            if (!is_string($key)) {
                throw new ApplicationException("Unknown HTTP option '" . (string) $key . "'");
            }

            if ($key === 'compression') {
                $values['compression'] = $this->buildCompressionOptions($value);

                continue;
            }

            if (!isset($mapping[$key])) {
                throw new ApplicationException("Unknown HTTP option '$key'");
            }

            [$property, $type] = $mapping[$key];

            $values[$property] = match ($type) {
                'int' => $this->requireIntOption($value, $key),
                'float' => $this->requireFloatOption($value, $key),
                'bool' => $this->requireBoolOption($value, $key),
            };
        }

        try {
            return new HttpServerOptions(
                maxRequestLineBytes: self::intOptionValue($values['maxRequestLineBytes']),
                maxHeaderBytes: self::intOptionValue($values['maxHeaderBytes']),
                maxHeaderCount: self::intOptionValue($values['maxHeaderCount']),
                maxBodyBytes: self::intOptionValue($values['maxBodyBytes']),
                keepAliveTimeout: self::floatOptionValue($values['keepAliveTimeout']),
                readChunkSize: self::intOptionValue($values['readChunkSize']),
                includeDateHeader: self::boolOptionValue($values['includeDateHeader']),
                http2Enabled: self::boolOptionValue($values['http2Enabled']),
                http2MaxConcurrentStreams: self::intOptionValue($values['http2MaxConcurrentStreams']),
                http2MaxFrameSize: self::intOptionValue($values['http2MaxFrameSize']),
                http2InitialWindowSize: self::intOptionValue($values['http2InitialWindowSize']),
                compression: self::compressionOptionValue($values['compression']),
                requestHeaderTimeout: self::floatOptionValue($values['requestHeaderTimeout']),
                requestBodyTimeout: self::floatOptionValue($values['requestBodyTimeout']),
                maxLeadingEmptyLines: self::intOptionValue($values['maxLeadingEmptyLines']),
            );
        } catch (InvalidArgumentException $error) {
            throw new ApplicationException('Invalid HTTP options: ' . $error->getMessage(), 0, $error);
        }
    }

    public function buildServerOptions(): ServerOptions
    {
        $raw = $this->app->config('http.server_options', []);

        if ($raw === null) {
            $raw = [];
        }

        if ($raw instanceof ServerOptions) {
            return $raw;
        }

        if (!is_array($raw)) {
            throw new ApplicationException("Configuration 'http.server_options' must be an array or ServerOptions");
        }

        $defaults = new ServerOptions();
        $values = [
            'backlog' => $defaults->backlog,
            'maxConnections' => $defaults->maxConnections,
            'readTimeout' => $defaults->readTimeout,
            'writeTimeout' => $defaults->writeTimeout,
            'readChunkSize' => $defaults->readChunkSize,
            'reusePort' => $defaults->reusePort,
            'tls' => $defaults->tls,
            'idleTimeout' => $defaults->idleTimeout,
        ];

        $mapping = [
            'backlog' => ['backlog', 'int'],
            'max_connections' => ['maxConnections', 'int'],
            'read_timeout' => ['readTimeout', 'float'],
            'write_timeout' => ['writeTimeout', 'float'],
            'read_chunk_size' => ['readChunkSize', 'int'],
            'reuse_port' => ['reusePort', 'bool'],
            'idle_timeout' => ['idleTimeout', 'float'],
        ];

        foreach ($raw as $key => $value) {
            if (!is_string($key)) {
                throw new ApplicationException("Unknown server option '" . (string) $key . "'");
            }

            if ($key === 'tls') {
                $values['tls'] = $this->buildTlsOptions($value);

                continue;
            }

            if (!isset($mapping[$key])) {
                throw new ApplicationException("Unknown server option '$key'");
            }

            [$property, $type] = $mapping[$key];

            $values[$property] = match ($type) {
                'int' => $this->requireIntOption($value, $key, 'server'),
                'float' => $this->requireFloatOption($value, $key, 'server'),
                'bool' => $this->requireBoolOption($value, $key, 'server'),
            };
        }

        try {
            return new ServerOptions(
                backlog: self::intOptionValue($values['backlog']),
                maxConnections: self::intOptionValue($values['maxConnections']),
                readTimeout: self::floatOptionValue($values['readTimeout']),
                writeTimeout: self::floatOptionValue($values['writeTimeout']),
                readChunkSize: self::intOptionValue($values['readChunkSize']),
                reusePort: self::boolOptionValue($values['reusePort']),
                tls: self::tlsOptionValue($values['tls']),
                idleTimeout: self::floatOptionValue($values['idleTimeout']),
            );
        } catch (InvalidArgumentException $error) {
            throw new ApplicationException('Invalid server options: ' . $error->getMessage(), 0, $error);
        }
    }

    private function buildCompressionOptions(mixed $value): CompressionOptions
    {
        if ($value instanceof CompressionOptions) {
            return $value;
        }

        if (is_bool($value)) {
            try {
                return new CompressionOptions(enabled: $value);
            } catch (InvalidArgumentException $error) {
                throw new ApplicationException('Invalid HTTP option compression: ' . $error->getMessage(), 0, $error);
            }
        }

        if (!is_array($value)) {
            throw new ApplicationException(
                "HTTP option 'compression' must be an array, a boolean or a CompressionOptions instance",
            );
        }

        $defaults = new CompressionOptions();
        $values = [
            'enabled' => $defaults->enabled,
            'algorithms' => $defaults->algorithms,
            'gzipLevel' => $defaults->gzipLevel,
            'zstdLevel' => $defaults->zstdLevel,
            'brotliLevel' => $defaults->brotliLevel,
            'deflateLevel' => $defaults->deflateLevel,
            'minSize' => $defaults->minSize,
            'compressibleTypes' => $defaults->compressibleTypes,
            'addVary' => $defaults->addVary,
            'weakEtag' => $defaults->weakEtag,
        ];

        $mapping = [
            'enabled' => ['enabled', 'bool'],
            'algorithms' => ['algorithms', 'string_list'],
            'gzip_level' => ['gzipLevel', 'int'],
            'zstd_level' => ['zstdLevel', 'int'],
            'brotli_level' => ['brotliLevel', 'int'],
            'deflate_level' => ['deflateLevel', 'int'],
            'min_size' => ['minSize', 'int'],
            'compressible_types' => ['compressibleTypes', 'string_list'],
            'add_vary' => ['addVary', 'bool'],
            'weak_etag' => ['weakEtag', 'bool'],
        ];

        foreach ($value as $key => $option) {
            if (!is_string($key) || !isset($mapping[$key])) {
                throw new ApplicationException("Unknown compression option '" . (string) $key . "'");
            }

            [$property, $type] = $mapping[$key];

            $values[$property] = match ($type) {
                'int' => $this->requireIntOption($option, $key, 'compression'),
                'bool' => $this->requireBoolOption($option, $key, 'compression'),
                'string_list' => $this->requireStringListOption($option, $key),
            };
        }

        try {
            return new CompressionOptions(
                enabled: self::boolOptionValue($values['enabled']),
                algorithms: self::stringListOptionValue($values['algorithms']),
                gzipLevel: self::intOptionValue($values['gzipLevel']),
                zstdLevel: self::intOptionValue($values['zstdLevel']),
                brotliLevel: self::intOptionValue($values['brotliLevel']),
                deflateLevel: self::intOptionValue($values['deflateLevel']),
                minSize: self::intOptionValue($values['minSize']),
                compressibleTypes: self::stringListOptionValue($values['compressibleTypes']),
                addVary: self::boolOptionValue($values['addVary']),
                weakEtag: self::boolOptionValue($values['weakEtag']),
            );
        } catch (InvalidArgumentException $error) {
            throw new ApplicationException('Invalid compression options: ' . $error->getMessage(), 0, $error);
        }
    }

    private function buildTlsOptions(mixed $value): ?TlsOptions
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof TlsOptions) {
            return $value;
        }

        if (!is_array($value)) {
            throw new ApplicationException("Server option 'tls' must be an array, a TlsOptions instance or null");
        }

        $localCert = null;
        $localKey = null;
        $passphrase = null;
        $alpnProtocols = [];
        $verifyPeer = false;
        $ciphers = null;
        $handshakeTimeout = 5.0;
        $allowSelfSigned = false;
        $verifyPeerName = true;
        $minimumTlsVersion = '1.2';

        foreach ($value as $key => $option) {
            if (!is_string($key)) {
                throw new ApplicationException("Unknown TLS option '" . (string) $key . "'");
            }

            switch ($key) {
                case 'local_cert':
                case 'cert':
                    if (!is_string($option) || trim($option) === '') {
                        throw new ApplicationException("TLS option '$key' must be a non-empty string");
                    }
                    $localCert = $option;
                    break;
                case 'local_key':
                case 'key':
                    if ($option !== null && !is_string($option)) {
                        throw new ApplicationException("TLS option '$key' must be a string or null");
                    }
                    $localKey = $option;
                    break;
                case 'passphrase':
                    if ($option !== null && !is_string($option)) {
                        throw new ApplicationException("TLS option 'passphrase' must be a string or null");
                    }
                    $passphrase = $option;
                    break;
                case 'alpn_protocols':
                    $alpnProtocols = $this->requireStringListOption($option, 'alpn_protocols');
                    break;
                case 'verify_peer':
                    $verifyPeer = $this->requireBoolOption($option, 'verify_peer', 'TLS');
                    break;
                case 'ciphers':
                    if ($option !== null && !is_string($option)) {
                        throw new ApplicationException("TLS option 'ciphers' must be a string or null");
                    }
                    $ciphers = $option;
                    break;
                case 'handshake_timeout':
                    $handshakeTimeout = $this->requireFloatOption($option, 'handshake_timeout', 'TLS');
                    break;
                case 'allow_self_signed':
                    $allowSelfSigned = $this->requireBoolOption($option, 'allow_self_signed', 'TLS');
                    break;
                case 'verify_peer_name':
                    $verifyPeerName = $this->requireBoolOption($option, 'verify_peer_name', 'TLS');
                    break;
                case 'minimum_tls_version':
                    if (!is_string($option)) {
                        throw new ApplicationException("TLS option 'minimum_tls_version' must be a string");
                    }
                    $minimumTlsVersion = $option;
                    break;
                default:
                    throw new ApplicationException("Unknown TLS option '$key'");
            }
        }

        if ($localCert === null) {
            throw new ApplicationException("TLS option 'local_cert' is required");
        }

        try {
            return new TlsOptions(
                localCert: $localCert,
                localKey: $localKey,
                passphrase: $passphrase,
                alpnProtocols: $alpnProtocols,
                verifyPeer: $verifyPeer,
                ciphers: $ciphers,
                handshakeTimeout: $handshakeTimeout,
                allowSelfSigned: $allowSelfSigned,
                verifyPeerName: $verifyPeerName,
                minimumTlsVersion: $minimumTlsVersion,
            );
        } catch (InvalidArgumentException $error) {
            throw new ApplicationException('Invalid TLS options: ' . $error->getMessage(), 0, $error);
        }
    }

    private function requireIntOption(mixed $value, string $key, string $prefix = 'HTTP'): int
    {
        if (!is_int($value)) {
            throw new ApplicationException(sprintf('%s option \'%s\' must be an integer', $prefix, $key));
        }

        return $value;
    }

    private function requireFloatOption(mixed $value, string $key, string $prefix = 'HTTP'): float
    {
        if (!is_int($value) && !is_float($value)) {
            throw new ApplicationException(sprintf('%s option \'%s\' must be a number', $prefix, $key));
        }

        return (float) $value;
    }

    private function requireBoolOption(mixed $value, string $key, string $prefix = 'HTTP'): bool
    {
        if (!is_bool($value)) {
            throw new ApplicationException(sprintf('%s option \'%s\' must be a boolean', $prefix, $key));
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private function requireStringListOption(mixed $value, string $key): array
    {
        if (!is_array($value)) {
            throw new ApplicationException(sprintf("HTTP option '%s' must be a list of strings", $key));
        }

        $list = [];

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new ApplicationException(sprintf("HTTP option '%s' must be a list of strings", $key));
            }

            $list[] = $item;
        }

        return $list;
    }

    private static function intOptionValue(mixed $value): int
    {
        if (!is_int($value)) {
            throw new ApplicationException('Internal HTTP option type mismatch: expected integer');
        }

        return $value;
    }

    private static function floatOptionValue(mixed $value): float
    {
        if (!is_int($value) && !is_float($value)) {
            throw new ApplicationException('Internal HTTP option type mismatch: expected number');
        }

        return (float) $value;
    }

    private static function boolOptionValue(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new ApplicationException('Internal HTTP option type mismatch: expected boolean');
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private static function stringListOptionValue(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApplicationException('Internal HTTP option type mismatch: expected string list');
        }

        $list = [];

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new ApplicationException('Internal HTTP option type mismatch: expected string list');
            }

            $list[] = $item;
        }

        return $list;
    }

    private static function compressionOptionValue(mixed $value): CompressionOptions
    {
        if (!$value instanceof CompressionOptions) {
            throw new ApplicationException('Internal HTTP option type mismatch: expected CompressionOptions');
        }

        return $value;
    }

    private static function tlsOptionValue(mixed $value): ?TlsOptions
    {
        if ($value !== null && !$value instanceof TlsOptions) {
            throw new ApplicationException('Internal server option type mismatch: expected TlsOptions');
        }

        return $value;
    }
}
