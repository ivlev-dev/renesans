<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Mailer\Address;
use Renesans\Mailer\Exception\MailerException;
use Renesans\Mailer\Exception\NotificationException;
use Renesans\Mailer\MailMessage;
use Renesans\Mailer\Mailer;
use Renesans\Bindings\Mailer\MailerServiceProvider;
use Renesans\Mailer\Notification\AnonymousNotifiable;
use Renesans\Mailer\Notification\CallbackNotificationQueue;
use Renesans\Mailer\Notification\Channel\ArrayChannel;
use Renesans\Mailer\Notification\Channel\DatabaseChannel;
use Renesans\Mailer\Notification\Channel\MailChannel;
use Renesans\Mailer\Notification\Channel\MemoryChannel;
use Renesans\Mailer\Notification\ChannelInterface;
use Renesans\Mailer\Notification\Notification;
use Renesans\Mailer\Notification\NotificationInterface;
use Renesans\Mailer\Notification\NotificationManager;
use Renesans\Mailer\Notification\NotificationStoreInterface;
use Renesans\Mailer\Notification\Notifiable;
use Renesans\Mailer\Notification\NotifiableInterface;
use Renesans\Mailer\Template\PhpFileTemplateRenderer;
use Renesans\Mailer\Template\StringTemplateRenderer;
use Renesans\Mailer\Template\TemplateRendererInterface;
use Renesans\Mailer\Transport\MemoryTransport;
use Stringable;
use Throwable;

final class MailerServiceProviderNotificationsTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            $this->removeDirectory($path);
        }

        $this->paths = [];
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-mailer-notifications-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config = []): Application
    {
        $app = new Application($this->tempDirectory(), new Config($config), new Env());
        $app->register(new MailerServiceProvider());
        $app->boot();

        return $app;
    }

    #[Test]
    public function registersTemplateRendererAndNotificationManagerByDefault(): void
    {
        $app = $this->app([
            'mail' => [
                'driver' => 'memory',
                'from' => 'no-reply@example.com',
            ],
        ]);

        $templateRenderer = $app->get(TemplateRendererInterface::class);
        self::assertInstanceOf(StringTemplateRenderer::class, $templateRenderer);
        self::assertSame($templateRenderer, $app->get(TemplateRendererInterface::class));

        $mailer = $app->get(Mailer::class);
        self::assertInstanceOf(Mailer::class, $mailer);
        self::assertSame($templateRenderer, $mailer->getTemplateRenderer());
        self::assertInstanceOf(MemoryTransport::class, $mailer->transport());

        $manager = $app->get(NotificationManager::class);
        self::assertInstanceOf(NotificationManager::class, $manager);
        self::assertSame($manager, $app->get(NotificationManager::class));
        self::assertTrue($manager->hasChannel('mail'));
        self::assertInstanceOf(MailChannel::class, $manager->channel('mail'));
        self::assertFalse($manager->hasChannel('memory'));
        self::assertNull($manager->queueAdapter());

        $manager->send(
            new ProviderTestNotifiable('user@example.com'),
            new ProviderTestNotification(['mail']),
        );

        $transport = $mailer->transport();
        self::assertInstanceOf(MemoryTransport::class, $transport);
        self::assertSame(1, $transport->count());
        $message = $transport->last();
        self::assertNotNull($message);
        self::assertSame('user@example.com', $message->to[0]->email);
        self::assertSame('Hello Provider', $message->subject);
        self::assertSame('<p>Hello Provider</p>', $message->htmlBody);
        self::assertSame('Hello Provider', $message->textBody);

        $app->shutdown();
    }

    #[Test]
    public function buildsPhpTemplatesChannelsQueueAndLoggerFromConfiguration(): void
    {
        $base = $this->tempDirectory();
        mkdir($base . '/templates', 0777, true);
        file_put_contents($base . '/templates/layout.php', '<html><body><?= $content ?></body></html>');
        file_put_contents($base . '/templates/welcome.php', '<p><?= $esc($name) ?></p>');

        $database = [];
        $queued = [];
        $logger = new ProviderTestLogger();
        $custom = new class () implements ChannelInterface {
            /**
             * @var list<NotificationInterface>
             */
            public array $received = [];

            public function send(object $notifiable, NotificationInterface $notification): void
            {
                $this->received[] = $notification;
            }
        };
        $customService = new class () implements ChannelInterface {
            public int $calls = 0;

            public function send(object $notifiable, NotificationInterface $notification): void
            {
                $this->calls++;
            }
        };

        $app = new Application($base, new Config([
            'mail' => [
                'driver' => 'memory',
                'from' => 'no-reply@example.com',
                'templates' => [
                    'driver' => 'php',
                    'path' => 'templates',
                    'layout' => 'layout.php',
                ],
                'notifications' => [
                    'mail' => true,
                    'memory' => true,
                    'array' => true,
                    'database' => [
                        'store' => static function (
                            object $notifiable,
                            NotificationInterface $notification,
                            array $data,
                        ) use (&$database): void {
                            $database[] = [$notifiable, $notification, $data];
                        },
                    ],
                    'channels' => [
                        'custom' => $custom,
                        'custom_service' => 'app.custom_channel',
                    ],
                    'queue' => static function (
                        object $notifiable,
                        NotificationInterface $notification,
                        ?int $delay,
                        int $maxAttempts,
                    ) use (&$queued): void {
                        $queued[] = [$notifiable, $notification, $delay, $maxAttempts];
                    },
                    'logger' => $logger,
                ],
            ],
        ]), new Env());
        $app->getContainer()->value('app.custom_channel', $customService);
        $app->register(new MailerServiceProvider());
        $app->boot();

        $renderer = $app->get(TemplateRendererInterface::class);
        self::assertInstanceOf(PhpFileTemplateRenderer::class, $renderer);
        $mailer = $app->get(Mailer::class);
        self::assertInstanceOf(Mailer::class, $mailer);
        self::assertSame($renderer, $mailer->getTemplateRenderer());

        $message = $mailer->sendTemplate(
            $mailer->template()
                ->to('to@example.com')
                ->subjectTemplate('Welcome {{ name }}')
                ->htmlTemplate('welcome.php')
                ->with('name', '<User>'),
        );
        self::assertSame('<html><body><p>&lt;User&gt;</p></body></html>', $message->htmlBody);
        $transport = $mailer->transport();
        self::assertInstanceOf(MemoryTransport::class, $transport);
        self::assertSame(1, $transport->count());

        $manager = $app->get(NotificationManager::class);
        self::assertInstanceOf(NotificationManager::class, $manager);
        self::assertTrue($manager->hasChannel('mail'));
        self::assertTrue($manager->hasChannel('memory'));
        self::assertTrue($manager->hasChannel('array'));
        self::assertTrue($manager->hasChannel('database'));
        self::assertTrue($manager->hasChannel('custom'));
        self::assertTrue($manager->hasChannel('custom_service'));
        $memoryChannel = $manager->channel('memory');
        self::assertInstanceOf(MemoryChannel::class, $memoryChannel);
        $arrayChannel = $manager->channel('array');
        self::assertInstanceOf(ArrayChannel::class, $arrayChannel);
        self::assertInstanceOf(DatabaseChannel::class, $manager->channel('database'));
        self::assertInstanceOf(CallbackNotificationQueue::class, $manager->queueAdapter());

        $notifiable = new ProviderTestNotifiable('user@example.com');
        $notification = new ProviderTestNotification([
            'memory',
            'array',
            'database',
            'custom',
            'custom_service',
        ]);
        $manager->send($notifiable, $notification);

        self::assertSame(1, $memoryChannel->count());
        self::assertSame(1, $arrayChannel->count());
        self::assertCount(1, $database);
        self::assertSame($notifiable, $database[0][0]);
        self::assertSame($notification, $database[0][1]);
        self::assertSame(['type' => 'provider'], $database[0][2]);
        self::assertSame([$notification], $custom->received);
        self::assertSame(1, $customService->calls);

        $manager->sendLater($notifiable, $notification, 45);
        self::assertCount(1, $queued);
        self::assertSame($notifiable, $queued[0][0]);
        self::assertSame($notification, $queued[0][1]);
        self::assertSame(45, $queued[0][2]);
        self::assertSame(3, $queued[0][3]);

        try {
            $manager->send($notifiable, new ProviderTestNotification(['missing-channel']));
            self::fail('Expected NotificationException');
        } catch (NotificationException $error) {
            self::assertStringContainsString('missing-channel', $error->getMessage());
        }

        self::assertCount(1, $logger->records);
        self::assertSame('missing-channel', $logger->records[0]['context']['channel']);

        $app->shutdown();
    }

    #[Test]
    public function preservesPreRegisteredTemplateRendererAndResolvesDatabaseStoreService(): void
    {
        $customRenderer = new class () implements TemplateRendererInterface {
            /**
             * @param array<string, mixed> $data
             */
            public function render(string $template, array $data = [], bool $escape = true): string
            {
                return 'CUSTOM:' . $template;
            }
        };
        $store = new ProviderTestStore();

        $base = $this->tempDirectory();
        $app = new Application($base, new Config([
            'mail' => [
                'driver' => 'memory',
                'notifications' => [
                    'mail' => false,
                    'database' => true,
                ],
            ],
        ]), new Env());
        $container = $app->getContainer();
        $container->value(TemplateRendererInterface::class, $customRenderer);
        $container->value('app.notification_store', $store);
        $container->value(NotificationStoreInterface::class, $store);
        $app->register(new MailerServiceProvider());
        $app->boot();

        $mailer = $app->get(Mailer::class);
        self::assertInstanceOf(Mailer::class, $mailer);
        self::assertSame($customRenderer, $mailer->getTemplateRenderer());
        self::assertSame($customRenderer, $app->get(TemplateRendererInterface::class));

        $message = $mailer->sendTemplate(
            $mailer->template()
                ->to('to@example.com')
                ->htmlTemplate('ignored-template'),
        );
        self::assertSame('CUSTOM:ignored-template', $message->htmlBody);

        $manager = $app->get(NotificationManager::class);
        self::assertInstanceOf(NotificationManager::class, $manager);
        self::assertFalse($manager->hasChannel('mail'));
        self::assertTrue($manager->hasChannel('database'));

        $notifiable = new ProviderTestNotifiable('user@example.com');
        $notification = new ProviderTestNotification(['database']);
        $manager->send($notifiable, $notification);

        self::assertCount(1, $store->stored);
        self::assertSame($notifiable, $store->stored[0]['notifiable']);
        self::assertSame($notification, $store->stored[0]['notification']);
        self::assertSame(['type' => 'provider'], $store->stored[0]['data']);

        $app->shutdown();
    }

    #[Test]
    public function rejectsInvalidTemplateAndNotificationConfiguration(): void
    {
        $cases = [
            ['mail' => ['driver' => 'memory', 'templates' => 'invalid']],
            ['mail' => ['driver' => 'memory', 'templates' => ['driver' => 'unknown']]],
            ['mail' => ['driver' => 'memory', 'templates' => ['driver' => 'php']]],
            ['mail' => ['driver' => 'memory', 'templates' => ['driver' => 'php', 'path' => 'missing-dir']]],
            ['mail' => ['driver' => 'memory', 'notifications' => 'invalid']],
            ['mail' => ['driver' => 'memory', 'notifications' => ['memory' => 'yes']]],
            ['mail' => ['driver' => 'memory', 'notifications' => ['mail' => 'missing.service']]],
            ['mail' => ['driver' => 'memory', 'notifications' => ['channels' => 'invalid']]],
            ['mail' => ['driver' => 'memory', 'notifications' => ['channels' => ['custom' => 123]]]],
            ['mail' => ['driver' => 'memory', 'notifications' => ['queue' => 123]]],
            ['mail' => ['driver' => 'memory', 'notifications' => ['logger' => 123]]],
            ['mail' => ['driver' => 'memory', 'notifications' => ['database' => true]]],
            ['mail' => ['driver' => 'memory', 'notifications' => ['database' => ['enabled' => true]]]],
            ['mail' => ['driver' => 'memory', 'notifications' => ['database' => 'invalid']]],
        ];

        foreach ($cases as $config) {
            $app = new Application($this->tempDirectory(), new Config($config), new Env());
            $app->register(new MailerServiceProvider());

            try {
                $app->boot();
                $app->get(Mailer::class);
                $app->get(NotificationManager::class);
                self::fail('Expected MailerException for config: ' . json_encode($config));
            } catch (MailerException) {
                self::addToAssertionCount(1);
            } finally {
                if (!$app->isShutdown()) {
                    try {
                        $app->shutdown();
                    } catch (Throwable) {
                    }
                }
            }
        }
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path . '/' . $entry;

            if (is_dir($child)) {
                $this->removeDirectory($child);
            } else {
                @unlink($child);
            }
        }

        @rmdir($path);
    }
}

final class ProviderTestNotifiable implements NotifiableInterface
{
    use Notifiable;

    public function __construct(
        private readonly string $email,
    ) {
    }

    protected function notificationRoute(string $channel, ?NotificationInterface $notification = null): mixed
    {
        return $channel === 'mail' ? $this->email : null;
    }
}

final class ProviderTestNotification extends Notification
{
    /**
     * @param list<string> $channels
     */
    public function __construct(
        private readonly array $channels = ['mail'],
    ) {
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return MailMessage::make()
            ->subjectTemplate('Hello Provider')
            ->htmlTemplate('<p>Hello Provider</p>')
            ->textTemplate('Hello Provider');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['type' => 'provider'];
    }
}

final class ProviderTestStore implements NotificationStoreInterface
{
    /**
     * @var list<array{notifiable: object, notification: NotificationInterface, data: array<string, mixed>}>
     */
    public array $stored = [];

    public function store(object $notifiable, NotificationInterface $notification, array $data): void
    {
        $this->stored[] = [
            'notifiable' => $notifiable,
            'notification' => $notification,
            'data' => $data,
        ];
    }
}

final class ProviderTestLogger extends AbstractLogger
{
    /**
     * @var list<array{level: mixed, message: string, context: array<array-key, mixed>}>
     */
    public array $records = [];

    /**
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
