<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability\Internal;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Renesans\Application\Application;
use Renesans\Observability\AccessLog\AccessLogFormat;
use Renesans\Observability\AccessLog\AccessLogMiddleware;
use Renesans\Observability\AccessLog\AccessLogOptions;
use Renesans\Observability\Exception\ObservabilityException;
use Throwable;

/**
 * @internal
 */
final class AccessLogRegistrar
{
    public static function register(Application $app): void
    {
        ContainerHelper::registerSingleton(
            $app,
            AccessLogOptions::class,
            static function () use ($app): AccessLogOptions {
                $accessLog = ConfigReader::section(ConfigReader::config($app), 'access_log');
                $level = ConfigReader::stringOption(
                    $accessLog,
                    'level',
                    'info',
                    "observability.access_log.level",
                );
                $format = self::resolveAccessLogFormat($accessLog);
                $excludePaths = ConfigReader::stringListOption(
                    $accessLog,
                    'exclude_paths',
                    ConfigReader::DEFAULT_EXCLUDE_PATHS,
                    "observability.access_log.exclude_paths",
                );
                $trustedProxies = ConfigReader::stringListOption(
                    $accessLog,
                    'trusted_proxies',
                    [],
                    "observability.access_log.trusted_proxies",
                );

                try {
                    return new AccessLogOptions($level, $format, $excludePaths, $trustedProxies);
                } catch (Throwable $error) {
                    throw new ObservabilityException(
                        'Invalid observability access log configuration: ' . $error->getMessage(),
                        0,
                        $error,
                    );
                }
            },
        );
        ContainerHelper::registerSingleton($app, AccessLogMiddleware::class, static function () use ($app): AccessLogMiddleware {
            $accessLog = ConfigReader::section(ConfigReader::config($app), 'access_log');
            $logger = self::resolveAccessLogLogger($app, $accessLog);
            $options = ContainerHelper::resolve($app, AccessLogOptions::class, AccessLogOptions::class);

            return new AccessLogMiddleware($logger, $options);
        });
    }

    /**
     * @param array<string, mixed> $accessLog
     */
    private static function resolveAccessLogFormat(array $accessLog): AccessLogFormat
    {
        if (!array_key_exists('format', $accessLog) || $accessLog['format'] === null) {
            return AccessLogFormat::Json;
        }

        $format = $accessLog['format'];

        if ($format instanceof AccessLogFormat) {
            return $format;
        }

        if (!is_string($format)) {
            throw new ObservabilityException(
                "Configuration 'observability.access_log.format' must be 'json', 'logfmt' or AccessLogFormat",
            );
        }

        $resolved = AccessLogFormat::tryFrom(strtolower(trim($format)));

        if ($resolved === null) {
            throw new ObservabilityException(
                sprintf("Unsupported observability access log format '%s'", $format),
            );
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $accessLog
     */
    private static function resolveAccessLogLogger(Application $app, array $accessLog): LoggerInterface
    {
        $logger = $accessLog['logger'] ?? null;

        if ($logger instanceof LoggerInterface) {
            return $logger;
        }

        if (is_string($logger) && trim($logger) !== '') {
            return ContainerHelper::resolve($app, trim($logger), LoggerInterface::class);
        }

        if ($logger !== null) {
            throw new ObservabilityException(
                "Configuration 'observability.access_log.logger' must be a LoggerInterface instance or service id",
            );
        }

        $container = $app->getContainer();

        if ($container->isRegistered(LoggerInterface::class)) {
            return ContainerHelper::resolve($app, LoggerInterface::class, LoggerInterface::class);
        }

        return new NullLogger();
    }
}
