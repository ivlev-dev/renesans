<?php

declare(strict_types=1);

namespace Renesans\Bindings\Mailer\Internal;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Renesans\Application\Application;
use Renesans\Mailer\Exception\MailerException;
use Renesans\Mailer\MessageRenderer;
use Renesans\Mailer\Transport\LogTransport;
use Renesans\Mailer\Transport\MemoryTransport;
use Renesans\Mailer\Transport\NullTransport;
use Renesans\Mailer\Transport\SmtpAuthMethod;
use Renesans\Mailer\Transport\SmtpEncryption;
use Renesans\Mailer\Transport\SmtpOptions;
use Renesans\Mailer\Transport\SmtpTransport;
use Renesans\Mailer\Transport\TransportInterface;
use Throwable;

/**
 * @internal
 */
final class TransportFactory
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

    public static function buildTransport(Application $app): TransportInterface
    {
        $config = ConfigReader::config($app);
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

            return ContainerHelper::resolve($app, $id, TransportInterface::class);
        }

        if ($override !== null) {
            throw new MailerException(
                "Configuration 'mailer.transport' must be a TransportInterface instance or service id",
            );
        }

        $driver = self::driver($config);
        $renderer = ContainerHelper::resolve($app, MessageRenderer::class, MessageRenderer::class);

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
            return ContainerHelper::resolve($app, MemoryTransport::class, MemoryTransport::class);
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
        $log = ConfigReader::section($config, 'log');
        $logger = self::resolveLogger($app, $log, $config);
        $level = strtolower(ConfigReader::stringOption($log, 'level', 'info', 'mailer.log.level'));

        if (!isset(self::LOG_LEVELS[$level])) {
            throw new MailerException(sprintf("Invalid mailer log level '%s'", $level));
        }

        $maxBodyBytes = ConfigReader::nullableIntOption($log, 'max_body_bytes', 'mailer.log.max_body_bytes');
        $includeBody = ConfigReader::boolOption($log, 'include_body', false, 'mailer.log.include_body');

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
        $smtp = ConfigReader::section($config, 'smtp');
        $tls = ConfigReader::section($smtp, 'tls');
        $host = ConfigReader::stringOption($smtp, 'host', 'localhost', 'mailer.smtp.host');
        $port = ConfigReader::intOption($smtp, 'port', 25, 'mailer.smtp.port');
        $encryption = self::resolveEncryption($smtp);
        $authMethod = self::resolveAuthMethod($smtp);
        $username = ConfigReader::nullableStringOption($smtp, 'username', 'mailer.smtp.username');
        $password = ConfigReader::nullableStringOption($smtp, 'password', 'mailer.smtp.password');
        $timeout = ConfigReader::floatOption($smtp, 'timeout', 10.0, 'mailer.smtp.timeout');
        $heloDomain = ConfigReader::nullableStringOption($smtp, 'helo_domain', 'mailer.smtp.helo_domain');
        $verifyPeer = ConfigReader::boolOptionIn($smtp, $tls, 'verify_peer', true, 'mailer.smtp.verify_peer');
        $verifyPeerName = ConfigReader::boolOptionIn(
            $smtp,
            $tls,
            'verify_peer_name',
            true,
            'mailer.smtp.verify_peer_name',
        );
        $caFile = ConfigReader::nullableStringOptionIn($smtp, $tls, 'ca_file', 'mailer.smtp.ca_file');
        $peerName = ConfigReader::nullableStringOptionIn($smtp, $tls, 'peer_name', 'mailer.smtp.peer_name');
        $allowSelfSigned = ConfigReader::boolOptionIn(
            $smtp,
            $tls,
            'allow_self_signed',
            false,
            'mailer.smtp.allow_self_signed',
        );
        $maxResponseLineBytes = ConfigReader::intOption(
            $smtp,
            'max_response_line_bytes',
            4096,
            'mailer.smtp.max_response_line_bytes',
        );
        $maxMessageBytes = ConfigReader::nullableIntOption(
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
            return ContainerHelper::resolve($app, trim($logger), LoggerInterface::class);
        }

        if ($logger !== null) {
            throw new MailerException(
                "Configuration 'mailer.log.logger' must be a LoggerInterface instance or service id",
            );
        }

        if ($app->getContainer()->isRegistered(LoggerInterface::class)) {
            return ContainerHelper::resolve($app, LoggerInterface::class, LoggerInterface::class);
        }

        return new NullLogger();
    }
}
