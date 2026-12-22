<?php

declare(strict_types=1);

namespace Renesans\Bindings\Mailer;

use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Bindings\Mailer\Internal\ConfigReader;
use Renesans\Bindings\Mailer\Internal\ContainerHelper;
use Renesans\Bindings\Mailer\Internal\DkimFactory;
use Renesans\Bindings\Mailer\Internal\MailerFactory;
use Renesans\Bindings\Mailer\Internal\NotificationFactory;
use Renesans\Bindings\Mailer\Internal\TransportFactory;
use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\MessageRenderer;
use Renesans\Mailer\Notification\NotificationManager;
use Renesans\Mailer\Template\TemplateRendererInterface;
use Renesans\Mailer\Transport\TransportInterface;

final class MailerServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        ConfigReader::config($app);

        $container = $app->getContainer();
        $preRegisteredSigner = $container->isRegistered(DkimSigner::class);

        ContainerHelper::registerSingleton(
            $app,
            MessageRenderer::class,
            static fn (): MessageRenderer => new MessageRenderer(),
        );
        ContainerHelper::registerSingleton(
            $app,
            TemplateRendererInterface::class,
            static function () use ($app): TemplateRendererInterface {
                return MailerFactory::buildTemplateRenderer($app);
            },
        );
        ContainerHelper::registerSingleton(
            $app,
            NotificationManager::class,
            static function () use ($app): NotificationManager {
                return NotificationFactory::buildNotificationManager($app);
            },
        );
        ContainerHelper::registerSingleton(
            $app,
            TransportInterface::class,
            static function () use ($app): TransportInterface {
                return TransportFactory::buildTransport($app);
            },
        );
        ContainerHelper::registerSingleton($app, DkimSigner::class, static function () use ($app): DkimSigner {
            return DkimFactory::buildSigner($app);
        });
        ContainerHelper::registerSingleton(
            $app,
            Mailer::class,
            static function () use ($app, $preRegisteredSigner): Mailer {
                return MailerFactory::buildMailer($app, $preRegisteredSigner);
            },
        );
    }

    public function boot(Application $app): void
    {
    }
}
