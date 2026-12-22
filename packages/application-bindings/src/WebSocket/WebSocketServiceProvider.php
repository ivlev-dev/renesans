<?php

declare(strict_types=1);

namespace Renesans\Bindings\WebSocket;

use Renesans\WebSocket\WebSocketClientFactory;
use Renesans\WebSocket\WebSocketOptions;
use Renesans\WebSocket\WebSocketServer;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\WebSocket\Exception\WebSocketException;
use Throwable;

final class WebSocketServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        self::config($app);

        self::registerSingleton(
            $app,
            WebSocketOptions::class,
            static function () use ($app): WebSocketOptions {
                return self::buildOptions($app);
            },
        );
        self::registerSingleton($app, WebSocketServer::class, static function () use ($app): WebSocketServer {
            $options = self::resolve($app, WebSocketOptions::class, WebSocketOptions::class);

            return new WebSocketServer($options);
        });
        self::registerSingleton(
            $app,
            WebSocketClientFactory::class,
            static function () use ($app): WebSocketClientFactory {
                $options = self::resolve($app, WebSocketOptions::class, WebSocketOptions::class);

                return new WebSocketClientFactory($options, self::resolveTimeout($app));
            },
        );
    }

    public function boot(Application $app): void
    {
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(Application $app): array
    {
        $value = $app->getConfig()->get('websocket');

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new WebSocketException("Configuration 'websocket' must be an array");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function buildOptions(Application $app): WebSocketOptions
    {
        $section = self::config($app);
        $config = self::optionsConfig($section);
        $tls = self::tlsConfig($section, $config);

        $maxFrameBytes = self::intOption(
            $config,
            ['max_frame_bytes', 'maxFrameBytes'],
            1_048_576,
            'websocket.max_frame_bytes',
        );
        $maxMessageBytes = self::intOption(
            $config,
            ['max_message_bytes', 'maxMessageBytes'],
            16_777_216,
            'websocket.max_message_bytes',
        );
        $subprotocols = self::stringListOption(
            $config,
            ['subprotocols'],
            [],
            'websocket.subprotocols',
        );
        $autoPong = self::boolOption(
            $config,
            ['auto_pong', 'autoPong'],
            true,
            'websocket.auto_pong',
        );
        $allowedOrigins = self::nullableStringListOption(
            $config,
            ['allowed_origins', 'allowedOrigins'],
            'websocket.allowed_origins',
        );
        $tlsVerifyPeer = self::boolOptionIn(
            $config,
            $tls,
            ['tls_verify_peer', 'verify_peer'],
            true,
            'websocket.tls.verify_peer',
        );
        $tlsVerifyPeerName = self::boolOptionIn(
            $config,
            $tls,
            ['tls_verify_peer_name', 'verify_peer_name'],
            true,
            'websocket.tls.verify_peer_name',
        );
        $tlsCaFile = self::nullableStringOptionIn(
            $config,
            $tls,
            ['tls_ca_file', 'ca_file'],
            'websocket.tls.ca_file',
        );
        $tlsPeerName = self::nullableStringOptionIn(
            $config,
            $tls,
            ['tls_peer_name', 'peer_name'],
            'websocket.tls.peer_name',
        );
        $tlsAllowSelfSigned = self::boolOptionIn(
            $config,
            $tls,
            ['tls_allow_self_signed', 'allow_self_signed'],
            false,
            'websocket.tls.allow_self_signed',
        );

        try {
            return new WebSocketOptions(
                maxFrameBytes: $maxFrameBytes,
                maxMessageBytes: $maxMessageBytes,
                subprotocols: $subprotocols,
                autoPong: $autoPong,
                allowedOrigins: $allowedOrigins,
                tlsVerifyPeer: $tlsVerifyPeer,
                tlsVerifyPeerName: $tlsVerifyPeerName,
                tlsCaFile: $tlsCaFile,
                tlsPeerName: $tlsPeerName,
                tlsAllowSelfSigned: $tlsAllowSelfSigned,
            );
        } catch (Throwable $error) {
            if ($error instanceof WebSocketException) {
                throw $error;
            }

            throw new WebSocketException(
                'Invalid WebSocket configuration: ' . $error->getMessage(),
                0,
                $error,
            );
        }
    }

    /**
     * @param array<string, mixed> $section
     * @return array<string, mixed>
     */
    private static function optionsConfig(array $section): array
    {
        if (!array_key_exists('options', $section) || $section['options'] === null) {
            return $section;
        }

        $options = $section['options'];

        if (!is_array($options)) {
            throw new WebSocketException("Configuration 'websocket.options' must be an array");
        }

        /** @var array<string, mixed> $options */
        return $options;
    }

    /**
     * @param array<string, mixed> $section
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function tlsConfig(array $section, array $config): array
    {
        $tls = $section['tls'] ?? $config['tls'] ?? null;

        if ($tls === null) {
            return [];
        }

        if (!is_array($tls)) {
            throw new WebSocketException("Configuration 'websocket.tls' must be an array");
        }

        /** @var array<string, mixed> $tls */
        return $tls;
    }

    private static function resolveTimeout(Application $app): ?float
    {
        $section = self::config($app);
        $config = self::optionsConfig($section);
        $timeout = $section['timeout'] ?? $config['timeout'] ?? null;

        if ($timeout === null) {
            return null;
        }

        if (!is_int($timeout) && !is_float($timeout)) {
            throw new WebSocketException("Configuration 'websocket.timeout' must be a number or null");
        }

        $value = (float) $timeout;

        if (!is_finite($value) || $value < 0.0) {
            throw new WebSocketException("Configuration 'websocket.timeout' must be a finite non-negative number");
        }

        return $value;
    }

    private static function registerSingleton(Application $app, string $id, callable $factory): void
    {
        $container = $app->getContainer();

        if ($container->isRegistered($id)) {
            return;
        }

        $container->singleton($id, $factory);
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    private static function resolve(Application $app, string $id, string $type): object
    {
        try {
            $service = $app->getContainer()->get($id);
        } catch (Throwable $error) {
            throw new WebSocketException(
                sprintf("Unable to resolve WebSocket service '%s': %s", $id, $error->getMessage()),
                0,
                $error,
            );
        }

        if (!$service instanceof $type) {
            throw new WebSocketException(sprintf("Service '%s' must implement %s", $id, $type));
        }

        return $service;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $keys
     */
    private static function intOption(array $config, array $keys, int $default, string $path): int
    {
        $value = self::findValue($config, $keys);

        if ($value === null) {
            return $default;
        }

        if (!is_int($value)) {
            throw new WebSocketException(sprintf("Configuration '%s' must be an integer", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $keys
     */
    private static function boolOption(array $config, array $keys, bool $default, string $path): bool
    {
        $value = self::findValue($config, $keys);

        if ($value === null) {
            return $default;
        }

        if (!is_bool($value)) {
            throw new WebSocketException(sprintf("Configuration '%s' must be a boolean", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $fallback
     * @param list<string> $keys
     */
    private static function boolOptionIn(
        array $config,
        array $fallback,
        array $keys,
        bool $default,
        string $path,
    ): bool {
        foreach ($keys as $key) {
            if (array_key_exists($key, $config)) {
                return self::boolOption($config, [$key], $default, $path);
            }
        }

        foreach ($keys as $key) {
            if (array_key_exists($key, $fallback)) {
                return self::boolOption($fallback, [$key], $default, $path);
            }
        }

        return $default;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $keys
     * @param list<string> $default
     * @return list<string>
     */
    private static function stringListOption(array $config, array $keys, array $default, string $path): array
    {
        $value = self::findValue($config, $keys);

        if ($value === null) {
            return $default;
        }

        if (!is_array($value)) {
            throw new WebSocketException(sprintf("Configuration '%s' must be an array of strings", $path));
        }

        $result = [];

        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw new WebSocketException(sprintf("Configuration '%s' must contain only non-empty strings", $path));
            }

            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $keys
     * @return list<string>|null
     */
    private static function nullableStringListOption(array $config, array $keys, string $path): ?array
    {
        $found = false;

        foreach ($keys as $key) {
            if (array_key_exists($key, $config)) {
                $found = true;
                break;
            }
        }

        if (!$found) {
            return null;
        }

        $value = self::findValue($config, $keys);

        if ($value === null) {
            return null;
        }

        if (!is_array($value)) {
            throw new WebSocketException(sprintf("Configuration '%s' must be an array of strings or null", $path));
        }

        $result = [];

        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw new WebSocketException(sprintf("Configuration '%s' must contain only non-empty strings", $path));
            }

            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $fallback
     * @param list<string> $keys
     */
    private static function nullableStringOptionIn(
        array $config,
        array $fallback,
        array $keys,
        string $path,
    ): ?string {
        foreach ($keys as $key) {
            if (array_key_exists($key, $config)) {
                return self::nullableStringValue($config[$key], $path);
            }
        }

        foreach ($keys as $key) {
            if (array_key_exists($key, $fallback)) {
                return self::nullableStringValue($fallback[$key], $path);
            }
        }

        return null;
    }

    private static function nullableStringValue(mixed $value, string $path): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || trim($value) === '') {
            throw new WebSocketException(sprintf("Configuration '%s' must be a non-empty string or null", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $keys
     */
    private static function findValue(array $config, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $config)) {
                return $config[$key];
            }
        }

        return null;
    }
}
