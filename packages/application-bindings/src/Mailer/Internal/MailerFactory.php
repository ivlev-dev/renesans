<?php

declare(strict_types=1);

namespace Renesans\Bindings\Mailer\Internal;

use Renesans\Application\Application;
use Renesans\Mailer\Address;
use Renesans\Mailer\Exception\MailerException;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\MessageRenderer;
use Renesans\Mailer\Template\PhpFileTemplateRenderer;
use Renesans\Mailer\Template\StringTemplateRenderer;
use Renesans\Mailer\Template\TemplateRendererInterface;
use Renesans\Mailer\Transport\TransportInterface;
use Throwable;

/**
 * @internal
 */
final class MailerFactory
{
    public static function buildMailer(Application $app, bool $preRegisteredSigner): Mailer
    {
        $config = ConfigReader::config($app);
        $transport = ContainerHelper::resolve($app, TransportInterface::class, TransportInterface::class);
        $renderer = ContainerHelper::resolve($app, MessageRenderer::class, MessageRenderer::class);
        $templateRenderer = ContainerHelper::resolve(
            $app,
            TemplateRendererInterface::class,
            TemplateRendererInterface::class,
        );
        $from = self::buildDefaultFrom($config);
        $signer = DkimFactory::resolveSigner($app, $config, $preRegisteredSigner);

        return new Mailer($transport, $from, $signer, $renderer, $templateRenderer);
    }

    public static function buildTemplateRenderer(Application $app): TemplateRendererInterface
    {
        $config = ConfigReader::config($app);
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
        $driver = strtolower(ConfigReader::stringOption($templates, 'driver', 'string', 'mailer.templates.driver'));

        if ($driver === 'string' || $driver === 'inline') {
            return new StringTemplateRenderer();
        }

        if ($driver === 'php' || $driver === 'file' || $driver === 'files') {
            $path = ConfigReader::requiredString($templates, 'path', 'mailer.templates.path');

            if (!str_starts_with($path, '/') && preg_match('/^[A-Za-z]:/', $path) !== 1) {
                $path = $app->basePath($path);
            }

            $layout = ConfigReader::nullableStringOption($templates, 'layout', 'mailer.templates.layout');

            return new PhpFileTemplateRenderer($path, $layout === null ? null : trim($layout));
        }

        throw new MailerException(sprintf("Unsupported mailer template driver '%s'", $driver));
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function buildDefaultFrom(array $config): Address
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
}
