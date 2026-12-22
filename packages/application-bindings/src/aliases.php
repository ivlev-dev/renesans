<?php

declare(strict_types=1);

/**
 * BC-алиасы ServiceProvider-ов, перенесённых из доменных пакетов в renesans/application-bindings.
 * Старые FQCN доступны, если установлен renesans/application-bindings.
 */

$aliases = [
    'Renesans\\Bindings\\Cache\\CacheServiceProvider' => 'Renesans\\Cache\\CacheServiceProvider',
    'Renesans\\Bindings\\Csrf\\CsrfServiceProvider' => 'Renesans\\Csrf\\CsrfServiceProvider',
    'Renesans\\Bindings\\Events\\EventServiceProvider' => 'Renesans\\Events\\EventServiceProvider',
    'Renesans\\Bindings\\Features\\FeaturesServiceProvider' => 'Renesans\\Features\\FeaturesServiceProvider',
    'Renesans\\Bindings\\Filesystem\\FilesystemServiceProvider' => 'Renesans\\Filesystem\\FilesystemServiceProvider',
    'Renesans\\Bindings\\Logger\\LoggerServiceProvider' => 'Renesans\\Logger\\LoggerServiceProvider',
    'Renesans\\Bindings\\Mailer\\MailerServiceProvider' => 'Renesans\\Mailer\\MailerServiceProvider',
    'Renesans\\Bindings\\Migrations\\MigrationServiceProvider' => 'Renesans\\Migrations\\MigrationServiceProvider',
    'Renesans\\Bindings\\Observability\\ObservabilityServiceProvider' => 'Renesans\\Observability\\ObservabilityServiceProvider',
    'Renesans\\Bindings\\Orm\\OrmServiceProvider' => 'Renesans\\Orm\\OrmServiceProvider',
    'Renesans\\Bindings\\Orm\\Provider\\OrmServiceProvider' => 'Renesans\\Orm\\Provider\\OrmServiceProvider',
    'Renesans\\Bindings\\Queue\\QueueServiceProvider' => 'Renesans\\Queue\\QueueServiceProvider',
    'Renesans\\Bindings\\RateLimit\\RateLimitServiceProvider' => 'Renesans\\RateLimit\\RateLimitServiceProvider',
    'Renesans\\Bindings\\Scheduler\\SchedulerServiceProvider' => 'Renesans\\Scheduler\\SchedulerServiceProvider',
    'Renesans\\Bindings\\Security\\SecurityServiceProvider' => 'Renesans\\Security\\SecurityServiceProvider',
    'Renesans\\Bindings\\Session\\SessionServiceProvider' => 'Renesans\\Session\\SessionServiceProvider',
    'Renesans\\Bindings\\Webhooks\\WebhooksServiceProvider' => 'Renesans\\Webhooks\\WebhooksServiceProvider',
    'Renesans\\Bindings\\WebSocket\\WebSocketServiceProvider' => 'Renesans\\WebSocket\\WebSocketServiceProvider',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
