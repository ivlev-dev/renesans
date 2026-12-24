<?php

declare(strict_types=1);

namespace Renesans\Redis;

final class RedisOptions
{
    public const int DEFAULT_MAX_RESPONSE_BYTES = 64 * 1024 * 1024;

    public const float DEFAULT_SUBSCRIBE_RECONNECT_TIMEOUT = 30.0;

    public const float DEFAULT_SUBSCRIBE_RECONNECT_INITIAL_DELAY = 0.1;

    public const float DEFAULT_SUBSCRIBE_RECONNECT_MAX_DELAY = 2.0;

    public readonly ?string $password;

    public readonly ?string $tlsPeerName;

    public readonly string $tlsMinVersion;

    public readonly bool $tls;

    public function __construct(
        public readonly string $host = '127.0.0.1',
        public readonly int $port = 6379,
        ?string $password = null,
        public readonly ?string $username = null,
        public readonly int $database = 0,
        public readonly float $connectTimeout = 5.0,
        public readonly float $commandTimeout = 30.0,
        public readonly string $clientName = 'renesans-redis',
        public readonly int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        ?bool $tls = null,
        public readonly ?string $tlsCaFile = null,
        public readonly ?string $tlsCert = null,
        public readonly ?string $tlsKey = null,
        public readonly ?string $tlsPassphrase = null,
        ?string $tlsPeerName = null,
        public readonly bool $tlsVerifyPeer = true,
        public readonly bool $tlsVerifyPeerName = true,
        string $tlsMinVersion = '1.2',
        ?string $auth = null,
        public readonly float $subscribeReconnectTimeout = self::DEFAULT_SUBSCRIBE_RECONNECT_TIMEOUT,
        public readonly float $subscribeReconnectInitialDelay = self::DEFAULT_SUBSCRIBE_RECONNECT_INITIAL_DELAY,
        public readonly float $subscribeReconnectMaxDelay = self::DEFAULT_SUBSCRIBE_RECONNECT_MAX_DELAY,
    ) {
        if ($password !== null && $auth !== null && $password !== $auth) {
            throw new \InvalidArgumentException('Redis options "password" and "auth" conflict');
        }

        $effectivePassword = $password ?? $auth;
        $this->password = $effectivePassword === null || $effectivePassword === '' ? null : $effectivePassword;

        if ($this->host === '') {
            throw new \InvalidArgumentException('Redis host must not be empty');
        }

        if ($this->port < 1 || $this->port > 65535) {
            throw new \InvalidArgumentException('Redis port must be between 1 and 65535');
        }

        if ($this->database < 0) {
            throw new \InvalidArgumentException('Redis database must not be negative');
        }

        self::validateTimeout($this->connectTimeout, 'Connect timeout');
        self::validateTimeout($this->commandTimeout, 'Command timeout');
        self::validateTimeout($this->subscribeReconnectTimeout, 'Subscribe reconnect timeout');
        self::validateTimeout($this->subscribeReconnectInitialDelay, 'Subscribe reconnect initial delay');
        self::validateTimeout($this->subscribeReconnectMaxDelay, 'Subscribe reconnect max delay');

        if ($this->subscribeReconnectMaxDelay < $this->subscribeReconnectInitialDelay) {
            throw new \InvalidArgumentException(
                'Subscribe reconnect max delay must not be less than initial delay',
            );
        }

        if ($this->clientName === '') {
            throw new \InvalidArgumentException('Redis client name must not be empty');
        }

        if ($this->maxResponseBytes < 1) {
            throw new \InvalidArgumentException('Redis max response size must be positive');
        }

        $this->tlsMinVersion = self::normalizeTlsMinVersion($tlsMinVersion);

        if ($tlsPeerName !== null) {
            $trimmedPeerName = \trim($tlsPeerName);

            if ($trimmedPeerName === '') {
                throw new \InvalidArgumentException('Redis option "tls_peer_name" must not be empty');
            }

            $this->tlsPeerName = $trimmedPeerName;
        } else {
            $this->tlsPeerName = null;
        }

        self::validateOptionalPath($this->tlsCaFile, 'tls_ca_file');
        self::validateOptionalPath($this->tlsCert, 'tls_cert');
        self::validateOptionalPath($this->tlsKey, 'tls_key');

        $hasTlsOptions = $this->tlsCaFile !== null
            || $this->tlsCert !== null
            || $this->tlsKey !== null
            || $this->tlsPassphrase !== null
            || $this->tlsPeerName !== null
            || !$this->tlsVerifyPeer
            || !$this->tlsVerifyPeerName
            || $this->tlsMinVersion !== '1.2';

        $this->tls = $tls ?? ($hasTlsOptions || !self::isLoopbackHost($this->host));

        if (!$this->tls && $hasTlsOptions) {
            throw new \InvalidArgumentException('Redis TLS options require tls to be enabled');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $username = self::nullableStringValue($config, 'username');
        $password = self::nullableStringValue($config, 'password');
        $auth = self::parseAuthOption($config);

        if ($auth !== null) {
            if ($username !== null && $auth[0] !== null && $username !== $auth[0]) {
                throw new \InvalidArgumentException('Redis options "username" and "auth" conflict');
            }

            if ($password !== null && $auth[1] !== null && $password !== $auth[1]) {
                throw new \InvalidArgumentException('Redis options "password" and "auth" conflict');
            }

            if ($username === null) {
                $username = $auth[0];
            }

            if ($password === null) {
                $password = $auth[1];
            }
        }

        $tls = self::boolOption($config, ['tls', 'ssl'], null);

        if ($tls === null && self::hasAnyOption($config, [
            'tls',
            'ssl',
            'tls_ca_file',
            'ca',
            'tls_cert',
            'tls_key',
            'tls_passphrase',
            'tls_peer_name',
            'tls_verify_peer',
            'tls_verify_peer_name',
            'tls_min_version',
        ])) {
            $tls = true;
        }

        return new self(
            host: self::stringValue($config, 'host', '127.0.0.1'),
            port: self::intValue($config, 'port', 6379),
            password: $password,
            username: $username,
            database: self::intValue($config, 'database', 0),
            connectTimeout: self::floatValue($config, 'connect_timeout', 5.0),
            commandTimeout: self::floatValue($config, 'command_timeout', 30.0),
            clientName: self::stringValue($config, 'client_name', 'renesans-redis'),
            subscribeReconnectTimeout: self::floatValue(
                $config,
                'subscribe_reconnect_timeout',
                self::DEFAULT_SUBSCRIBE_RECONNECT_TIMEOUT,
            ),
            subscribeReconnectInitialDelay: self::floatValue(
                $config,
                'subscribe_reconnect_initial_delay',
                self::DEFAULT_SUBSCRIBE_RECONNECT_INITIAL_DELAY,
            ),
            subscribeReconnectMaxDelay: self::floatValue(
                $config,
                'subscribe_reconnect_max_delay',
                self::DEFAULT_SUBSCRIBE_RECONNECT_MAX_DELAY,
            ),
            maxResponseBytes: self::intValue($config, 'max_response_bytes', self::DEFAULT_MAX_RESPONSE_BYTES),
            tls: $tls,
            tlsCaFile: self::stringOption($config, ['tls_ca_file', 'ca']),
            tlsCert: self::stringOption($config, ['tls_cert']),
            tlsKey: self::stringOption($config, ['tls_key']),
            tlsPassphrase: self::nullableStringValue($config, 'tls_passphrase'),
            tlsPeerName: self::stringOption($config, ['tls_peer_name']),
            tlsVerifyPeer: self::boolOption($config, ['tls_verify_peer'], true) ?? true,
            tlsVerifyPeerName: self::boolOption($config, ['tls_verify_peer_name'], true) ?? true,
            tlsMinVersion: self::stringValue($config, 'tls_min_version', '1.2'),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function fromDsn(string $dsn, array $overrides = []): self
    {
        $trimmed = \trim($dsn);

        if ($trimmed === '') {
            throw new \InvalidArgumentException('Redis DSN must not be empty');
        }

        $schemeSeparator = \strpos($trimmed, '://');

        if ($schemeSeparator === false) {
            throw new \InvalidArgumentException('Invalid Redis DSN');
        }

        $scheme = \strtolower(\substr($trimmed, 0, $schemeSeparator));

        if (!\in_array($scheme, ['redis', 'rediss', 'unix', 'redis+unix'], true)) {
            throw new \InvalidArgumentException('Unsupported Redis DSN scheme');
        }

        if ($scheme === 'unix' || $scheme === 'redis+unix') {
            $rest = \substr($trimmed, $schemeSeparator + 3);
            $queryPosition = \strpos($rest, '?');
            $pathPart = $queryPosition === false ? $rest : \substr($rest, 0, $queryPosition);
            $queryString = $queryPosition === false ? '' : \substr($rest, $queryPosition + 1);
            $parts = [
                'scheme' => $scheme,
                'path' => $pathPart,
                'query' => $queryString,
            ];
        } else {
            $parts = \parse_url($trimmed);

            if (!\is_array($parts)) {
                throw new \InvalidArgumentException('Invalid Redis DSN');
            }
        }

        $config = self::parseHostAndDatabase($scheme, $parts);
        $config += self::parseAuthOptions($parts);
        $queryConfig = self::parseQueryOptions((string) ($parts['query'] ?? ''));

        if ($scheme === 'rediss') {
            if (\array_key_exists('tls', $queryConfig) && !self::parseBool($queryConfig['tls'], 'tls')) {
                throw new \InvalidArgumentException('Redis DSN scheme rediss cannot be combined with tls=false');
            }

            $config['tls'] = true;
        }

        foreach ($queryConfig as $key => $value) {
            $config[$key] = $value;
        }

        $config = self::applyOverrides($config, $overrides, $scheme);

        return self::fromArray($config);
    }

    /**
     * @param array<string, mixed> $parts
     * @return array<string, mixed>
     */
    private static function parseHostAndDatabase(string $scheme, array $parts): array
    {
        $config = [];

        if ($scheme === 'unix' || $scheme === 'redis+unix') {
            $path = \rawurldecode((string) $parts['path']);

            if ($path === '' || $path[0] !== '/') {
                throw new \InvalidArgumentException('Redis Unix DSN path must be absolute');
            }

            $config['host'] = $path;

            return $config;
        }

        $host = $parts['host'] ?? null;

        if (!\is_string($host) || $host === '') {
            throw new \InvalidArgumentException('Redis DSN host is required');
        }

        if (\str_starts_with($host, '[') && \str_ends_with($host, ']')) {
            $host = \substr($host, 1, -1);
        }

        $config['host'] = $host;

        if (isset($parts['port'])) {
            $config['port'] = $parts['port'];
        }

        $path = (string) ($parts['path'] ?? '');

        if ($path !== '' && $path !== '/') {
            $rawDatabase = \rawurldecode($path);

            if (\preg_match('/^\/?[0-9]+$/', $rawDatabase) !== 1) {
                throw new \InvalidArgumentException('Redis database in DSN must be a non-negative integer');
            }

            $config['database'] = \ltrim($rawDatabase, '/');
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $parts
     * @return array<string, mixed>
     */
    private static function parseAuthOptions(array $parts): array
    {
        $config = [];

        if (isset($parts['user'])) {
            $user = \rawurldecode((string) $parts['user']);

            if ($user !== '') {
                $config['username'] = $user;
            }
        }

        if (isset($parts['pass'])) {
            $pass = \rawurldecode((string) $parts['pass']);

            if ($pass !== '') {
                $config['password'] = $pass;
            }
        }

        return $config;
    }

    /**
     * @return array<string, string>
     */
    private static function parseQueryOptions(string $query): array
    {
        $queryConfig = [];

        if ($query === '') {
            return $queryConfig;
        }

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
                'tls_ca_file', 'ca' => 'tls_ca_file',
                'tls_cert' => 'tls_cert',
                'tls_key' => 'tls_key',
                'tls_passphrase' => 'tls_passphrase',
                'tls_peer_name' => 'tls_peer_name',
                'tls_verify_peer' => 'tls_verify_peer',
                'tls_verify_peer_name' => 'tls_verify_peer_name',
                'tls_min_version' => 'tls_min_version',
                'db', 'database' => 'database',
                'auth' => 'auth',
                'username' => 'username',
                'password' => 'password',
                'connect_timeout' => 'connect_timeout',
                'command_timeout' => 'command_timeout',
                'subscribe_reconnect_timeout' => 'subscribe_reconnect_timeout',
                'subscribe_reconnect_initial_delay' => 'subscribe_reconnect_initial_delay',
                'subscribe_reconnect_max_delay' => 'subscribe_reconnect_max_delay',
                'client_name' => 'client_name',
                'max_response_bytes' => 'max_response_bytes',
                default => throw new \InvalidArgumentException(
                    \sprintf('Unsupported Redis DSN option "%s"', $rawKey),
                ),
            };

            if (\array_key_exists($canonical, $queryConfig) && $queryConfig[$canonical] !== $value) {
                throw new \InvalidArgumentException(
                    \sprintf('Conflicting Redis DSN option "%s"', $rawKey),
                );
            }

            $queryConfig[$canonical] = $value;
        }

        return $queryConfig;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function applyOverrides(array $config, array $overrides, string $scheme): array
    {
        foreach ($overrides as $key => $value) {
            if (
                $scheme === 'rediss'
                && \in_array($key, ['tls', 'ssl'], true)
                && $value !== null
                && !self::parseBool($value, $key)
            ) {
                throw new \InvalidArgumentException('Redis DSN scheme rediss cannot be combined with tls=false');
            }

            $config[$key] = $value;
        }

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $values = \get_object_vars($this);
        $values['password'] = $this->password === null ? null : '[redacted]';
        $values['tlsPassphrase'] = $this->tlsPassphrase === null ? null : '[redacted]';

        return $values;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: ?string, 1: ?string}|null
     */
    private static function parseAuthOption(array $config): ?array
    {
        if (!\array_key_exists('auth', $config) || $config['auth'] === null) {
            return null;
        }

        $auth = $config['auth'];

        if (\is_string($auth)) {
            return [null, $auth === '' ? null : $auth];
        }

        if (!\is_array($auth)) {
            throw new \InvalidArgumentException('Redis option "auth" must be a string or an array');
        }

        $username = null;
        $password = null;

        if (\array_is_list($auth)) {
            if (\count($auth) < 1 || \count($auth) > 2) {
                throw new \InvalidArgumentException('Redis option "auth" list must contain password or username and password');
            }

            if (\count($auth) === 2) {
                $username = self::requireNullableString($auth[0], 'auth');
            }

            $password = self::requireNullableString($auth[\count($auth) - 1], 'auth');
        } else {
            $unknown = \array_diff(\array_keys($auth), ['username', 'password']);

            if ($unknown !== []) {
                throw new \InvalidArgumentException('Redis option "auth" contains unsupported keys');
            }

            if (\array_key_exists('username', $auth)) {
                $username = self::requireNullableString($auth['username'], 'auth');
            }

            if (\array_key_exists('password', $auth)) {
                $password = self::requireNullableString($auth['password'], 'auth');
            }
        }

        return [$username, $password];
    }

    private static function requireNullableString(mixed $value, string $name): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!\is_string($value)) {
            throw new \InvalidArgumentException(\sprintf('Redis option "%s" must be a string', $name));
        }

        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringValue(array $config, string $key, string $default): string
    {
        if (!\array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        if (!\is_string($config[$key])) {
            throw new \InvalidArgumentException(\sprintf('Redis option "%s" must be a string', $key));
        }

        return $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $keys
     */
    private static function stringOption(array $config, array $keys): ?string
    {
        $found = null;
        $hasValue = false;

        foreach ($keys as $key) {
            if (!\array_key_exists($key, $config) || $config[$key] === null) {
                continue;
            }

            if (!\is_string($config[$key])) {
                throw new \InvalidArgumentException(\sprintf('Redis option "%s" must be a string', $key));
            }

            if ($hasValue && $found !== $config[$key]) {
                throw new \InvalidArgumentException(
                    \sprintf('Conflicting Redis options "%s"', \implode('" and "', $keys)),
                );
            }

            $found = $config[$key];
            $hasValue = true;
        }

        return $hasValue ? $found : null;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $keys
     */
    private static function boolOption(array $config, array $keys, ?bool $default): ?bool
    {
        $found = null;
        $hasValue = false;

        foreach ($keys as $key) {
            if (!\array_key_exists($key, $config) || $config[$key] === null) {
                continue;
            }

            $parsed = self::parseBool($config[$key], $key);

            if ($hasValue && $found !== $parsed) {
                throw new \InvalidArgumentException(
                    \sprintf('Conflicting Redis options "%s"', \implode('" and "', $keys)),
                );
            }

            $found = $parsed;
            $hasValue = true;
        }

        return $hasValue ? $found : $default;
    }

    private static function parseBool(mixed $value, string $key): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        if ($value === 0 || $value === 1) {
            return $value === 1;
        }

        if (\is_string($value)) {
            $normalized = \strtolower(\trim($value));

            if (\in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }

            if (\in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        throw new \InvalidArgumentException(\sprintf('Redis option "%s" must be a boolean', $key));
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $keys
     */
    private static function hasAnyOption(array $config, array $keys): bool
    {
        foreach ($keys as $key) {
            if (\array_key_exists($key, $config) && $config[$key] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function nullableStringValue(array $config, string $key): ?string
    {
        if (!\array_key_exists($key, $config) || $config[$key] === null || $config[$key] === '') {
            return null;
        }

        if (!\is_string($config[$key])) {
            throw new \InvalidArgumentException(\sprintf('Redis option "%s" must be a string', $key));
        }

        return $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intValue(array $config, string $key, int $default): int
    {
        if (!\array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        if (!\is_int($config[$key]) && !(\is_string($config[$key]) && \preg_match('/^-?\d+$/', $config[$key]) === 1)) {
            throw new \InvalidArgumentException(\sprintf('Redis option "%s" must be an integer', $key));
        }

        return (int) $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatValue(array $config, string $key, float $default): float
    {
        if (!\array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        if (!\is_int($config[$key]) && !\is_float($config[$key]) && !\is_string($config[$key])) {
            throw new \InvalidArgumentException(\sprintf('Redis option "%s" must be numeric', $key));
        }

        $value = (float) $config[$key];

        if (!\is_finite($value)) {
            throw new \InvalidArgumentException(\sprintf('Redis option "%s" must be finite', $key));
        }

        return $value;
    }

    private static function isLoopbackHost(string $host): bool
    {
        $normalized = \strtolower(\trim($host));

        if ($normalized === '') {
            return false;
        }

        if (\str_starts_with($normalized, '/') || \str_starts_with($normalized, 'unix://')) {
            return true;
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

    private static function normalizeTlsMinVersion(string $version): string
    {
        $normalized = \strtolower(\trim($version));

        if ($normalized !== '1.2' && $normalized !== '1.3') {
            throw new \InvalidArgumentException('Redis TLS minimum version must be 1.2 or 1.3');
        }

        return $normalized;
    }

    private static function validateOptionalPath(?string $path, string $name): void
    {
        if ($path === null) {
            return;
        }

        if (\trim($path) === '' || \str_contains($path, "\0")) {
            throw new \InvalidArgumentException(
                \sprintf('Redis option "%s" must be a non-empty file path', $name),
            );
        }
    }

    private static function validateTimeout(float $value, string $name): void
    {
        if (!\is_finite($value) || $value <= 0.0) {
            throw new \InvalidArgumentException($name . ' must be a finite positive number');
        }
    }
}
