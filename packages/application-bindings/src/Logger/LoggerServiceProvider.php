<?php

declare(strict_types=1);

namespace Renesans\Bindings\Logger;

use Renesans\Logger\LineFormatter;
use Renesans\Logger\Logger;
use Renesans\Logger\StreamHandler;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Logger\Exception\LoggerException;

final class LoggerServiceProvider implements ServiceProviderInterface
{
    /**
     * @var array<string, true>
     */
    private const LEVELS = [
        LogLevel::DEBUG => true,
        LogLevel::INFO => true,
        LogLevel::NOTICE => true,
        LogLevel::WARNING => true,
        LogLevel::ERROR => true,
        LogLevel::CRITICAL => true,
        LogLevel::ALERT => true,
        LogLevel::EMERGENCY => true,
    ];

    public function register(Application $app): void
    {
        $container = $app->getContainer();
        $container->singleton(Logger::class, static function (Application $app): Logger {
            return self::buildLogger($app);
        });
        $container->alias(LoggerInterface::class, Logger::class);
    }

    public function boot(Application $app): void
    {
    }

    private static function buildLogger(Application $app): Logger
    {
        $config = $app->getConfig();

        $channel = $config->get('logging.channel', 'app');

        if (!is_string($channel) || trim($channel) === '') {
            throw new LoggerException("Configuration 'logging.channel' must be a non-empty string");
        }

        $level = $config->get('logging.level', LogLevel::DEBUG);

        if (!is_string($level) || !isset(self::LEVELS[strtolower($level)])) {
            throw new LoggerException("Configuration 'logging.level' must be a valid log level");
        }

        $normalizedLevel = strtolower($level);

        $format = $config->get('logging.format', LineFormatter::DEFAULT_FORMAT);

        if (!is_string($format)) {
            throw new LoggerException("Configuration 'logging.format' must be a string");
        }

        if ($config->has('logging.handlers')) {
            $handlersConfig = $config->get('logging.handlers');

            if (!is_array($handlersConfig)) {
                throw new LoggerException("Configuration 'logging.handlers' must be an array");
            }
        } else {
            $handlersConfig = [];
        }

        if ($handlersConfig === []) {
            $handlersConfig = [
                [
                    'stream' => 'stderr',
                    'level' => $normalizedLevel,
                    'format' => $format,
                ],
            ];
        }

        $handlers = [];

        foreach ($handlersConfig as $index => $handlerConfig) {
            if (!is_array($handlerConfig)) {
                throw new LoggerException("Configuration 'logging.handlers' item $index must be an array");
            }

            $stream = array_key_exists('stream', $handlerConfig)
                ? $handlerConfig['stream']
                : 'stderr';

            if (!is_string($stream) && !is_resource($stream)) {
                throw new LoggerException(
                    "Configuration 'logging.handlers' item $index stream must be a string or resource",
                );
            }

            $handlerLevel = array_key_exists('level', $handlerConfig)
                ? $handlerConfig['level']
                : $normalizedLevel;

            if (!is_string($handlerLevel) || !isset(self::LEVELS[strtolower($handlerLevel)])) {
                throw new LoggerException(
                    "Configuration 'logging.handlers' item $index level must be a valid log level",
                );
            }

            $handlerFormat = array_key_exists('format', $handlerConfig)
                ? $handlerConfig['format']
                : $format;

            if (!is_string($handlerFormat)) {
                throw new LoggerException(
                    "Configuration 'logging.handlers' item $index format must be a string",
                );
            }

            $handlers[] = new StreamHandler(
                $stream,
                new LineFormatter($handlerFormat),
                strtolower($handlerLevel),
            );
        }

        $logger = new Logger($channel, $handlers);
        $app->onShutdown(static function () use ($handlers): void {
            foreach ($handlers as $handler) {
                $handler->close();
            }
        });

        return $logger;
    }
}
