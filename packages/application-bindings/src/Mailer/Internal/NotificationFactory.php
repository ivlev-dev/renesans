<?php

declare(strict_types=1);

namespace Renesans\Bindings\Mailer\Internal;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Renesans\Application\Application;
use Renesans\Mailer\Exception\MailerException;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Notification\CallbackNotificationQueue;
use Renesans\Mailer\Notification\Channel\ArrayChannel;
use Renesans\Mailer\Notification\Channel\DatabaseChannel;
use Renesans\Mailer\Notification\Channel\MailChannel;
use Renesans\Mailer\Notification\Channel\MemoryChannel;
use Renesans\Mailer\Notification\ChannelInterface;
use Renesans\Mailer\Notification\NotificationManager;
use Renesans\Mailer\Notification\NotificationQueueInterface;
use Renesans\Mailer\Notification\NotificationStoreInterface;

/**
 * @internal
 */
final class NotificationFactory
{
    public static function buildNotificationManager(Application $app): NotificationManager
    {
        $config = ConfigReader::config($app);
        $notifications = $config['notifications'] ?? null;

        if ($notifications instanceof NotificationManager) {
            return $notifications;
        }

        if ($notifications === null) {
            $notifications = [];
        }

        if (!is_array($notifications)) {
            throw new MailerException("Configuration 'mailer.notifications' must be an array or NotificationManager");
        }

        /** @var array<string, mixed> $notifications */
        $channels = [];
        $mail = array_key_exists('mail', $notifications) ? $notifications['mail'] : true;

        if ($mail !== false && $mail !== null) {
            if ($mail === true) {
                $channels['mail'] = new MailChannel(ContainerHelper::resolve($app, Mailer::class, Mailer::class));
            } elseif ($mail instanceof ChannelInterface) {
                $channels['mail'] = $mail;
            } elseif (is_string($mail) && trim($mail) !== '') {
                $channels['mail'] = ContainerHelper::resolve($app, trim($mail), ChannelInterface::class);
            } else {
                throw new MailerException(
                    "Configuration 'mailer.notifications.mail' must be a boolean, service id or ChannelInterface",
                );
            }
        }

        if (ConfigReader::boolOption($notifications, 'memory', false, 'mailer.notifications.memory')) {
            $channels['memory'] = new MemoryChannel();
        }

        if (ConfigReader::boolOption($notifications, 'array', false, 'mailer.notifications.array')) {
            $channels['array'] = new ArrayChannel();
        }

        $database = $notifications['database'] ?? null;

        if ($database !== null && $database !== false) {
            if ($database === true) {
                if (!$app->getContainer()->isRegistered(NotificationStoreInterface::class)) {
                    throw new MailerException(
                        "Configuration 'mailer.notifications.database' requires a NotificationStoreInterface service",
                    );
                }

                $channels['database'] = new DatabaseChannel(
                    ContainerHelper::resolve($app, NotificationStoreInterface::class, NotificationStoreInterface::class),
                );
            } elseif ($database instanceof DatabaseChannel) {
                $channels['database'] = $database;
            } elseif ($database instanceof NotificationStoreInterface) {
                $channels['database'] = new DatabaseChannel($database);
            } elseif (is_array($database)) {
                /** @var array<string, mixed> $database */
                if (ConfigReader::boolOption($database, 'enabled', true, 'mailer.notifications.database.enabled')) {
                    $channels['database'] = new DatabaseChannel(
                        self::resolveNotificationStore($app, $database['store'] ?? null),
                    );
                }
            } else {
                throw new MailerException(
                    "Configuration 'mailer.notifications.database' must be a boolean, array, DatabaseChannel or NotificationStoreInterface",
                );
            }
        }

        $custom = $notifications['channels'] ?? null;

        if ($custom !== null) {
            if (!is_array($custom)) {
                throw new MailerException("Configuration 'mailer.notifications.channels' must be an array");
            }

            foreach ($custom as $name => $channel) {
                if (!is_string($name) || trim($name) === '') {
                    throw new MailerException(
                        "Notification channel name in 'mailer.notifications.channels' must be a non-empty string",
                    );
                }

                if ($channel instanceof ChannelInterface) {
                    $channels[trim($name)] = $channel;
                } elseif (is_string($channel) && trim($channel) !== '') {
                    $channels[trim($name)] = ContainerHelper::resolve($app, trim($channel), ChannelInterface::class);
                } else {
                    throw new MailerException(sprintf(
                        "Notification channel '%s' must implement %s or be a service id",
                        $name,
                        ChannelInterface::class,
                    ));
                }
            }
        }

        return new NotificationManager(
            $channels,
            self::buildNotificationQueue($app, $notifications['queue'] ?? null),
            self::buildNotificationLogger($app, $notifications['logger'] ?? null),
        );
    }

    private static function resolveNotificationStore(Application $app, mixed $store): NotificationStoreInterface|callable
    {
        if ($store instanceof NotificationStoreInterface) {
            return $store;
        }

        if (!is_string($store)) {
            if (is_callable($store)) {
                return $store;
            }

            throw new MailerException(
                "Configuration 'mailer.notifications.database.store' must be a NotificationStoreInterface, callable or service id",
            );
        }

        $id = trim($store);

        if ($id === '') {
            throw new MailerException("Configuration 'mailer.notifications.database.store' must not be empty");
        }

        if ($app->getContainer()->isRegistered($id)) {
            $service = ContainerHelper::resolveService($app, $id, 'mailer.notifications.database.store');

            if ($service instanceof NotificationStoreInterface) {
                return $service;
            }

            if (is_callable($service)) {
                return $service;
            }

            throw new MailerException(sprintf(
                "Notification store service '%s' must implement %s or be callable",
                $id,
                NotificationStoreInterface::class,
            ));
        }

        if (is_callable($store)) {
            return $store;
        }

        throw new MailerException(sprintf(
            "Configuration 'mailer.notifications.database.store' references unknown service '%s'",
            $id,
        ));
    }

    private static function buildNotificationQueue(Application $app, mixed $queue): ?NotificationQueueInterface
    {
        if ($queue === null) {
            return null;
        }

        if ($queue instanceof NotificationQueueInterface) {
            return $queue;
        }

        if (is_string($queue)) {
            $id = trim($queue);

            if ($id === '') {
                throw new MailerException(
                    "Configuration 'mailer.notifications.queue' must be a non-empty string, callable or NotificationQueueInterface",
                );
            }

            if ($app->getContainer()->isRegistered($id)) {
                $service = ContainerHelper::resolveService($app, $id, 'mailer.notifications.queue');

                if ($service instanceof NotificationQueueInterface) {
                    return $service;
                }

                if (is_callable($service)) {
                    return new CallbackNotificationQueue($service);
                }

                throw new MailerException(sprintf(
                    "Notification queue service '%s' must implement %s or be callable",
                    $id,
                    NotificationQueueInterface::class,
                ));
            }

            if (is_callable($queue)) {
                return new CallbackNotificationQueue($queue);
            }

            throw new MailerException(sprintf(
                "Configuration 'mailer.notifications.queue' references unknown service '%s'",
                $id,
            ));
        }

        if (is_callable($queue)) {
            return new CallbackNotificationQueue($queue);
        }

        throw new MailerException(
            "Configuration 'mailer.notifications.queue' must be a NotificationQueueInterface, callable or service id",
        );
    }

    private static function buildNotificationLogger(Application $app, mixed $logger): LoggerInterface
    {
        if ($logger === null) {
            if ($app->getContainer()->isRegistered(LoggerInterface::class)) {
                return ContainerHelper::resolve($app, LoggerInterface::class, LoggerInterface::class);
            }

            return new NullLogger();
        }

        if ($logger instanceof LoggerInterface) {
            return $logger;
        }

        if (is_string($logger) && trim($logger) !== '') {
            return ContainerHelper::resolve($app, trim($logger), LoggerInterface::class);
        }

        throw new MailerException(
            "Configuration 'mailer.notifications.logger' must be a string, service id or LoggerInterface",
        );
    }
}
