<?php

declare(strict_types=1);

namespace Renesans\Bindings\Mailer;

use Renesans\Mailer\Address;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\MessageRenderer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Mailer\Dkim\DkimCanonicalization;
use Renesans\Mailer\Dkim\DkimOptions;
use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Exception\MailerException;
use Renesans\Mailer\Notification\CallbackNotificationQueue;
use Renesans\Mailer\Notification\Channel\ArrayChannel;
use Renesans\Mailer\Notification\Channel\DatabaseChannel;
use Renesans\Mailer\Notification\Channel\MailChannel;
use Renesans\Mailer\Notification\Channel\MemoryChannel;
use Renesans\Mailer\Notification\ChannelInterface;
use Renesans\Mailer\Notification\NotificationManager;
use Renesans\Mailer\Notification\NotificationQueueInterface;
use Renesans\Mailer\Notification\NotificationStoreInterface;
use Renesans\Mailer\Template\PhpFileTemplateRenderer;
use Renesans\Mailer\Template\StringTemplateRenderer;
use Renesans\Mailer\Template\TemplateRendererInterface;
use Renesans\Mailer\Transport\LogTransport;
use Renesans\Mailer\Transport\MemoryTransport;
use Renesans\Mailer\Transport\NullTransport;
use Renesans\Mailer\Transport\SmtpAuthMethod;
use Renesans\Mailer\Transport\SmtpEncryption;
use Renesans\Mailer\Transport\SmtpOptions;
use Renesans\Mailer\Transport\SmtpTransport;
use Renesans\Mailer\Transport\TransportInterface;
use Throwable;

final class MailerServiceProvider implements ServiceProviderInterface
{
    /**
     * @var array<string, true>
     */
    private const LOG_LEVELS = [
        'debug' => true,
        'info' => true,
        'notice' => true,
        'warning' => true,
        'error' => true,
        'critical' => true,
        'alert' => true,
        'emergency' => true,
    ];

    public function register(Application $app): void
    {
        self::config($app);

        $container = $app->getContainer();
        $preRegisteredSigner = $container->isRegistered(DkimSigner::class);

        self::registerSingleton(
            $app,
            MessageRenderer::class,
            static fn (): MessageRenderer => new MessageRenderer(),
        );
        self::registerSingleton(
            $app,
            TemplateRendererInterface::class,
            static function () use ($app): TemplateRendererInterface {
                return self::buildTemplateRenderer($app);
            },
        );
        self::registerSingleton(
            $app,
            NotificationManager::class,
            static function () use ($app): NotificationManager {
                return self::buildNotificationManager($app);
            },
        );
        self::registerSingleton(
            $app,
            TransportInterface::class,
            static function () use ($app): TransportInterface {
                return self::buildTransport($app);
            },
        );
        self::registerSingleton($app, DkimSigner::class, static function () use ($app): DkimSigner {
            $config = self::config($app);
            $dkim = $config['dkim'] ?? null;

            if ($dkim instanceof DkimSigner) {
                return $dkim;
            }

            if (!is_array($dkim)) {
                throw new MailerException(
                    "Configuration 'mailer.dkim' must be an array or DkimSigner instance",
                );
            }

            /** @var array<string, mixed> $dkim */
            return new DkimSigner(self::buildDkimOptions($dkim));
        });
        self::registerSingleton(
            $app,
            Mailer::class,
            static function () use ($app, $preRegisteredSigner): Mailer {
                $config = self::config($app);
                $transport = self::resolve($app, TransportInterface::class, TransportInterface::class);
                $renderer = self::resolve($app, MessageRenderer::class, MessageRenderer::class);
                $templateRenderer = self::resolve(
                    $app,
                    TemplateRendererInterface::class,
                    TemplateRendererInterface::class,
                );
                $from = self::buildDefaultFrom($config);
                $signer = self::resolveSigner($app, $config, $preRegisteredSigner);

                return new Mailer($transport, $from, $signer, $renderer, $templateRenderer);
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
        $config = $app->getConfig();

        $mailer = $config->get('mailer');

        if ($mailer !== null) {
            if (!is_array($mailer)) {
                throw new MailerException("Configuration 'mailer' must be an array");
            }

            /** @var array<string, mixed> $mailer */
            return $mailer;
        }

        $mail = $config->get('mail');

        if ($mail !== null) {
            if (!is_array($mail)) {
                throw new MailerException("Configuration 'mail' must be an array");
            }

            /** @var array<string, mixed> $mail */
            return $mail;
        }

        return [];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function section(array $config, string $key): array
    {
        $value = $config[$key] ?? null;

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new MailerException(sprintf("Configuration 'mailer.%s' must be an array", $key));
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function buildTransport(Application $app): TransportInterface
    {
        $config = self::config($app);
        $override = $config['transport'] ?? null;

        if ($override instanceof TransportInterface) {
            return $override;
        }

        if (is_string($override) && trim($override) !== '') {
            $id = trim($override);

            if ($id === TransportInterface::class) {
                throw new MailerException(
                    "Configuration 'mailer.transport' cannot reference " . TransportInterface::class . ' itself',
                );
            }

            return self::resolve($app, $id, TransportInterface::class);
        }

        if ($override !== null) {
            throw new MailerException(
                "Configuration 'mailer.transport' must be a TransportInterface instance or service id",
            );
        }

        $driver = self::driver($config);
        $renderer = self::resolve($app, MessageRenderer::class, MessageRenderer::class);

        return match ($driver) {
            'smtp' => self::buildSmtpTransport($app, $config, $renderer),
            'log' => self::buildLogTransport($app, $config, $renderer),
            'memory', 'array' => self::buildMemoryTransport($app, $renderer),
            'null' => new NullTransport(),
            default => throw new MailerException(sprintf("Unsupported mailer driver '%s'", $driver)),
        };
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function driver(array $config): string
    {
        foreach (['driver', 'default', 'mailer'] as $key) {
            if (!array_key_exists($key, $config)) {
                continue;
            }

            $value = $config[$key];

            if (!is_string($value) || trim($value) === '') {
                throw new MailerException(sprintf("Configuration 'mailer.%s' must be a non-empty string", $key));
            }

            return strtolower(trim($value));
        }

        return 'log';
    }

    private static function buildMemoryTransport(Application $app, MessageRenderer $renderer): MemoryTransport
    {
        if ($app->getContainer()->isRegistered(MemoryTransport::class)) {
            return self::resolve($app, MemoryTransport::class, MemoryTransport::class);
        }

        return new MemoryTransport($renderer);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function buildLogTransport(
        Application $app,
        array $config,
        MessageRenderer $renderer,
    ): LogTransport {
        $log = self::section($config, 'log');
        $logger = self::resolveLogger($app, $log, $config);
        $level = strtolower(self::stringOption($log, 'level', 'info', 'mailer.log.level'));

        if (!isset(self::LOG_LEVELS[$level])) {
            throw new MailerException(sprintf("Invalid mailer log level '%s'", $level));
        }

        $maxBodyBytes = self::nullableIntOption($log, 'max_body_bytes', 'mailer.log.max_body_bytes');
        $includeBody = self::boolOption($log, 'include_body', false, 'mailer.log.include_body');

        try {
            return new LogTransport(
                $logger,
                $renderer,
                null,
                $level,
                $maxBodyBytes,
                $includeBody,
            );
        } catch (Throwable $error) {
            if ($error instanceof MailerException) {
                throw $error;
            }

            throw new MailerException(
                'Invalid mailer log configuration: ' . $error->getMessage(),
                0,
                $error,
            );
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function buildSmtpTransport(
        Application $app,
        array $config,
        MessageRenderer $renderer,
    ): SmtpTransport {
        $smtp = self::section($config, 'smtp');
        $tls = self::section($smtp, 'tls');
        $host = self::stringOption($smtp, 'host', 'localhost', 'mailer.smtp.host');
        $port = self::intOption($smtp, 'port', 25, 'mailer.smtp.port');
        $encryption = self::resolveEncryption($smtp);
        $authMethod = self::resolveAuthMethod($smtp);
        $username = self::nullableStringOption($smtp, 'username', 'mailer.smtp.username');
        $password = self::nullableStringOption($smtp, 'password', 'mailer.smtp.password');
        $timeout = self::floatOption($smtp, 'timeout', 10.0, 'mailer.smtp.timeout');
        $heloDomain = self::nullableStringOption($smtp, 'helo_domain', 'mailer.smtp.helo_domain');
        $verifyPeer = self::boolOptionIn($smtp, $tls, 'verify_peer', true, 'mailer.smtp.verify_peer');
        $verifyPeerName = self::boolOptionIn(
            $smtp,
            $tls,
            'verify_peer_name',
            true,
            'mailer.smtp.verify_peer_name',
        );
        $caFile = self::nullableStringOptionIn($smtp, $tls, 'ca_file', 'mailer.smtp.ca_file');
        $peerName = self::nullableStringOptionIn($smtp, $tls, 'peer_name', 'mailer.smtp.peer_name');
        $allowSelfSigned = self::boolOptionIn(
            $smtp,
            $tls,
            'allow_self_signed',
            false,
            'mailer.smtp.allow_self_signed',
        );
        $maxResponseLineBytes = self::intOption(
            $smtp,
            'max_response_line_bytes',
            4096,
            'mailer.smtp.max_response_line_bytes',
        );
        $maxMessageBytes = self::nullableIntOption(
            $smtp,
            'max_message_bytes',
            'mailer.smtp.max_message_bytes',
        );

        try {
            $options = new SmtpOptions(
                host: $host,
                port: $port,
                encryption: $encryption,
                username: $username,
                password: $password,
                authMethod: $authMethod,
                timeout: $timeout,
                heloDomain: $heloDomain,
                verifyPeer: $verifyPeer,
                verifyPeerName: $verifyPeerName,
                caFile: $caFile,
                peerName: $peerName,
                allowSelfSigned: $allowSelfSigned,
                maxResponseLineBytes: $maxResponseLineBytes,
                maxMessageBytes: $maxMessageBytes,
            );
        } catch (Throwable $error) {
            if ($error instanceof MailerException) {
                throw $error;
            }

            throw new MailerException(
                'Invalid SMTP mailer configuration: ' . $error->getMessage(),
                0,
                $error,
            );
        }

        return new SmtpTransport($options, $renderer, $app->getLoop());
    }

    /**
     * @param array<string, mixed> $smtp
     */
    private static function resolveEncryption(array $smtp): SmtpEncryption
    {
        if (!array_key_exists('encryption', $smtp) || $smtp['encryption'] === null) {
            return SmtpEncryption::None;
        }

        $encryption = $smtp['encryption'];

        if ($encryption instanceof SmtpEncryption) {
            return $encryption;
        }

        if (!is_string($encryption)) {
            throw new MailerException("Configuration 'mailer.smtp.encryption' must be a string or SmtpEncryption");
        }

        return match (strtolower(trim($encryption))) {
            '', 'none' => SmtpEncryption::None,
            'starttls', 'tls_start' => SmtpEncryption::StartTls,
            'tls', 'smtps' => SmtpEncryption::Tls,
            default => throw new MailerException(
                sprintf("Unsupported mailer SMTP encryption '%s'", $encryption),
            ),
        };
    }

    /**
     * @param array<string, mixed> $smtp
     */
    private static function resolveAuthMethod(array $smtp): SmtpAuthMethod
    {
        if (!array_key_exists('auth_method', $smtp) || $smtp['auth_method'] === null) {
            return SmtpAuthMethod::Auto;
        }

        $authMethod = $smtp['auth_method'];

        if ($authMethod instanceof SmtpAuthMethod) {
            return $authMethod;
        }

        if (!is_string($authMethod)) {
            throw new MailerException("Configuration 'mailer.smtp.auth_method' must be a string or SmtpAuthMethod");
        }

        $resolved = SmtpAuthMethod::tryFrom(strtolower(trim($authMethod)));

        if ($resolved === null) {
            throw new MailerException(sprintf("Unsupported mailer SMTP auth method '%s'", $authMethod));
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function buildDefaultFrom(array $config): Address
    {
        $from = $config['from'] ?? null;

        if ($from === null) {
            return new Address('no-reply@example.com');
        }

        if ($from instanceof Address) {
            return $from;
        }

        if (is_string($from)) {
            if (trim($from) === '') {
                throw new MailerException("Configuration 'mailer.from' must be a non-empty string");
            }

            try {
                return Address::fromString($from);
            } catch (Throwable $error) {
                throw new MailerException(
                    'Invalid mailer default from address: ' . $error->getMessage(),
                    0,
                    $error,
                );
            }
        }

        if (!is_array($from)) {
            throw new MailerException("Configuration 'mailer.from' must be an array, string or Address");
        }

        $address = $from['address'] ?? 'no-reply@example.com';

        if (!is_string($address) || trim($address) === '') {
            throw new MailerException("Configuration 'mailer.from.address' must be a non-empty string");
        }

        $name = $from['name'] ?? null;

        if ($name !== null && !is_string($name)) {
            throw new MailerException("Configuration 'mailer.from.name' must be a string or null");
        }

        try {
            return new Address($address, $name === '' ? null : $name);
        } catch (Throwable $error) {
            throw new MailerException(
                'Invalid mailer default from address: ' . $error->getMessage(),
                0,
                $error,
            );
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function resolveSigner(
        Application $app,
        array $config,
        bool $preRegisteredSigner,
    ): ?DkimSigner {
        $dkim = $config['dkim'] ?? null;

        if ($dkim === false) {
            return null;
        }

        if ($dkim === null) {
            if (!$preRegisteredSigner) {
                return null;
            }

            return self::resolve($app, DkimSigner::class, DkimSigner::class);
        }

        if ($dkim instanceof DkimSigner) {
            return $dkim;
        }

        if (is_array($dkim) && array_key_exists('enabled', $dkim)) {
            $enabled = $dkim['enabled'];

            if (!is_bool($enabled)) {
                throw new MailerException("Configuration 'mailer.dkim.enabled' must be a boolean");
            }

            if (!$enabled) {
                return null;
            }
        }

        return self::resolve($app, DkimSigner::class, DkimSigner::class);
    }

    /**
     * @param array<string, mixed> $dkim
     */
    private static function buildDkimOptions(array $dkim): DkimOptions
    {
        $domain = self::requiredString($dkim, 'domain', 'mailer.dkim.domain');
        $selector = self::requiredString($dkim, 'selector', 'mailer.dkim.selector');
        $privateKey = $dkim['private_key'] ?? null;

        if (!is_string($privateKey) || trim($privateKey) === '') {
            if (!$privateKey instanceof \OpenSSLAsymmetricKey) {
                throw new MailerException(
                    "Configuration 'mailer.dkim.private_key' must be a non-empty PEM string, path or RSA key",
                );
            }
        }

        $headers = $dkim['headers'] ?? DkimOptions::DEFAULT_HEADERS;

        if (!is_array($headers)) {
            throw new MailerException("Configuration 'mailer.dkim.headers' must be an array of header names");
        }

        $normalizedHeaders = [];

        foreach ($headers as $header) {
            if (!is_string($header)) {
                throw new MailerException(
                    "Configuration 'mailer.dkim.headers' must contain only header name strings",
                );
            }

            $normalizedHeaders[] = $header;
        }

        if ($normalizedHeaders === []) {
            throw new MailerException("Configuration 'mailer.dkim.headers' must not be empty");
        }

        $headerCanonicalization = self::canonicalizationOption(
            $dkim,
            'header_canonicalization',
            DkimCanonicalization::Relaxed,
            'mailer.dkim.header_canonicalization',
        );
        $bodyCanonicalization = self::canonicalizationOption(
            $dkim,
            'body_canonicalization',
            DkimCanonicalization::Relaxed,
            'mailer.dkim.body_canonicalization',
        );
        $bodyLength = $dkim['body_length'] ?? false;

        if ($bodyLength !== false && !is_int($bodyLength)) {
            throw new MailerException("Configuration 'mailer.dkim.body_length' must be an integer or false");
        }

        $timestamp = self::nullableIntOption($dkim, 'timestamp', 'mailer.dkim.timestamp');
        $expiration = self::nullableIntOption($dkim, 'expiration', 'mailer.dkim.expiration');

        try {
            return new DkimOptions(
                domain: $domain,
                selector: $selector,
                privateKey: $privateKey,
                headers: $normalizedHeaders,
                headerCanonicalization: $headerCanonicalization,
                bodyCanonicalization: $bodyCanonicalization,
                bodyLength: $bodyLength,
                timestamp: $timestamp,
                expiration: $expiration,
            );
        } catch (Throwable $error) {
            if ($error instanceof MailerException) {
                throw $error;
            }

            throw new MailerException(
                'Invalid DKIM mailer configuration: ' . $error->getMessage(),
                0,
                $error,
            );
        }
    }

    /**
     * @param array<string, mixed> $dkim
     */
    private static function canonicalizationOption(
        array $dkim,
        string $key,
        DkimCanonicalization $default,
        string $path,
    ): DkimCanonicalization {
        if (!array_key_exists($key, $dkim) || $dkim[$key] === null) {
            return $default;
        }

        $value = $dkim[$key];

        if ($value instanceof DkimCanonicalization) {
            return $value;
        }

        if (!is_string($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be 'simple', 'relaxed' or DkimCanonicalization", $path));
        }

        $resolved = DkimCanonicalization::tryFrom(strtolower(trim($value)));

        if ($resolved === null) {
            throw new MailerException(sprintf("Unsupported DKIM canonicalization '%s'", $value));
        }

        return $resolved;
    }

    private static function buildTemplateRenderer(Application $app): TemplateRendererInterface
    {
        $config = self::config($app);
        $templates = $config['templates'] ?? null;

        if ($templates === null) {
            return new StringTemplateRenderer();
        }

        if ($templates instanceof TemplateRendererInterface) {
            return $templates;
        }

        if (!is_array($templates)) {
            throw new MailerException("Configuration 'mailer.templates' must be an array or TemplateRendererInterface");
        }

        /** @var array<string, mixed> $templates */
        $driver = strtolower(self::stringOption($templates, 'driver', 'string', 'mailer.templates.driver'));

        if ($driver === 'string' || $driver === 'inline') {
            return new StringTemplateRenderer();
        }

        if ($driver === 'php' || $driver === 'file' || $driver === 'files') {
            $path = self::requiredString($templates, 'path', 'mailer.templates.path');

            if (!str_starts_with($path, '/') && preg_match('/^[A-Za-z]:/', $path) !== 1) {
                $path = $app->basePath($path);
            }

            $layout = self::nullableStringOption($templates, 'layout', 'mailer.templates.layout');

            return new PhpFileTemplateRenderer($path, $layout === null ? null : trim($layout));
        }

        throw new MailerException(sprintf("Unsupported mailer template driver '%s'", $driver));
    }

    private static function buildNotificationManager(Application $app): NotificationManager
    {
        $config = self::config($app);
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
                $channels['mail'] = new MailChannel(self::resolve($app, Mailer::class, Mailer::class));
            } elseif ($mail instanceof ChannelInterface) {
                $channels['mail'] = $mail;
            } elseif (is_string($mail) && trim($mail) !== '') {
                $channels['mail'] = self::resolve($app, trim($mail), ChannelInterface::class);
            } else {
                throw new MailerException(
                    "Configuration 'mailer.notifications.mail' must be a boolean, service id or ChannelInterface",
                );
            }
        }

        if (self::boolOption($notifications, 'memory', false, 'mailer.notifications.memory')) {
            $channels['memory'] = new MemoryChannel();
        }

        if (self::boolOption($notifications, 'array', false, 'mailer.notifications.array')) {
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
                    self::resolve($app, NotificationStoreInterface::class, NotificationStoreInterface::class),
                );
            } elseif ($database instanceof DatabaseChannel) {
                $channels['database'] = $database;
            } elseif ($database instanceof NotificationStoreInterface) {
                $channels['database'] = new DatabaseChannel($database);
            } elseif (is_array($database)) {
                /** @var array<string, mixed> $database */
                if (self::boolOption($database, 'enabled', true, 'mailer.notifications.database.enabled')) {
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
                    $channels[trim($name)] = self::resolve($app, trim($channel), ChannelInterface::class);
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
            $service = self::resolveService($app, $id, 'mailer.notifications.database.store');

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
                $service = self::resolveService($app, $id, 'mailer.notifications.queue');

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
                return self::resolve($app, LoggerInterface::class, LoggerInterface::class);
            }

            return new NullLogger();
        }

        if ($logger instanceof LoggerInterface) {
            return $logger;
        }

        if (is_string($logger) && trim($logger) !== '') {
            return self::resolve($app, trim($logger), LoggerInterface::class);
        }

        throw new MailerException(
            "Configuration 'mailer.notifications.logger' must be a string, service id or LoggerInterface",
        );
    }

    private static function resolveService(Application $app, string $id, string $path): mixed
    {
        try {
            return $app->getContainer()->get($id);
        } catch (Throwable $error) {
            throw new MailerException(
                sprintf("Unable to resolve %s service '%s': %s", $path, $id, $error->getMessage()),
                0,
                $error,
            );
        }
    }

    /**
     * @param array<string, mixed> $log
     * @param array<string, mixed> $config
     */
    private static function resolveLogger(Application $app, array $log, array $config): LoggerInterface
    {
        $logger = $log['logger'] ?? $config['logger'] ?? null;

        if ($logger instanceof LoggerInterface) {
            return $logger;
        }

        if (is_string($logger) && trim($logger) !== '') {
            return self::resolve($app, trim($logger), LoggerInterface::class);
        }

        if ($logger !== null) {
            throw new MailerException(
                "Configuration 'mailer.log.logger' must be a LoggerInterface instance or service id",
            );
        }

        if ($app->getContainer()->isRegistered(LoggerInterface::class)) {
            return self::resolve($app, LoggerInterface::class, LoggerInterface::class);
        }

        return new NullLogger();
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
            throw new MailerException(
                sprintf("Unable to resolve mailer service '%s': %s", $id, $error->getMessage()),
                0,
                $error,
            );
        }

        if (!$service instanceof $type) {
            throw new MailerException(sprintf("Service '%s' must implement %s", $id, $type));
        }

        return $service;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function requiredString(array $config, string $key, string $path): string
    {
        if (!array_key_exists($key, $config)) {
            throw new MailerException(sprintf("Configuration '%s' is required", $path));
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new MailerException(sprintf("Configuration '%s' must be a non-empty string", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringOption(array $config, string $key, string $default, string $path): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new MailerException(sprintf("Configuration '%s' must be a non-empty string", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function nullableStringOption(array $config, string $key, string $path): ?string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        $value = $config[$key];

        if (!is_string($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be a string or null", $path));
        }

        return trim($value) === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $fallback
     */
    private static function nullableStringOptionIn(
        array $config,
        array $fallback,
        string $key,
        string $path,
    ): ?string {
        $source = array_key_exists($key, $config) ? $config : $fallback;

        return self::nullableStringOption($source, $key, $path);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function boolOption(array $config, string $key, bool $default, string $path): bool
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_bool($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be a boolean", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $fallback
     */
    private static function boolOptionIn(
        array $config,
        array $fallback,
        string $key,
        bool $default,
        string $path,
    ): bool {
        $source = array_key_exists($key, $config) ? $config : $fallback;

        return self::boolOption($source, $key, $default, $path);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default, string $path): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be an integer", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function nullableIntOption(array $config, string $key, string $path): ?int
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        $value = $config[$key];

        if (!is_int($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be an integer or null", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatOption(array $config, string $key, float $default, string $path): float
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !is_float($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be a number", $path));
        }

        return (float) $value;
    }
}
