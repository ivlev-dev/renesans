<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Renesans\Mailer\Address;
use Renesans\Mailer\Exception\NotificationException;
use Renesans\Mailer\MailMessage;
use Renesans\Mailer\Mailer;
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
use Renesans\Mailer\Notification\NotificationQueueInterface;
use Renesans\Mailer\Notification\NotificationStoreInterface;
use Renesans\Mailer\Notification\Notifiable;
use Renesans\Mailer\Notification\NotifiableInterface;
use Renesans\Mailer\Notification\ShouldQueue;
use Renesans\Mailer\Tests\Support\ShouldQueue as LegacyShouldQueue;
use Renesans\Mailer\Transport\MemoryTransport;
use RuntimeException;
use Stringable;

final class NotificationTest extends TestCase
{
    #[Test]
    public function sendsNotificationThroughMailChannelAndMemoryChannel(): void
    {
        $transport = new MemoryTransport();
        $mailer = new Mailer($transport, new Address('no-reply@example.com', 'App'));
        $memory = new MemoryChannel();
        $manager = new NotificationManager([
            'mail' => new MailChannel($mailer),
            'memory' => $memory,
        ]);
        $notifiable = new NotificationTestNotifiable('user@example.com');
        $notification = new NotificationTestMail(['mail', 'memory']);

        $manager->send($notifiable, $notification);

        self::assertSame(1, $transport->count());
        $message = $transport->last();
        self::assertNotNull($message);
        self::assertSame('no-reply@example.com', $message->from->email);
        self::assertSame('user@example.com', $message->to[0]->email);
        self::assertSame('Hi User', $message->subject);
        self::assertSame('<p>Hello User</p>', $message->htmlBody);
        self::assertSame('Hello User', $message->textBody);
        self::assertSame(1, $memory->count());
        $last = $memory->last();
        self::assertNotNull($last);
        self::assertSame($notifiable, $last['notifiable']);
        self::assertSame($notification, $last['notification']);
        self::assertSame(['type' => 'test', 'message' => 'Hello User'], $last['data']);
        self::assertSame([$notification], $memory->notifications());
    }

    #[Test]
    public function mailChannelUsesExplicitRecipientsAndArrayRoutes(): void
    {
        $transport = new MemoryTransport();
        $mailer = new Mailer($transport, new Address('from@example.com'));
        $channel = new MailChannel($mailer);

        $explicit = new NotificationTestMailMessage(
            MailMessage::make()
                ->to('explicit@example.com')
                ->subjectTemplate('Explicit')
                ->textTemplate('Body'),
        );
        $channel->send(new NotificationTestNotifiable('route@example.com'), $explicit);

        self::assertSame(1, $transport->count());
        $message = $transport->last();
        self::assertNotNull($message);
        self::assertCount(1, $message->to);
        self::assertSame('explicit@example.com', $message->to[0]->email);

        $multi = new NotificationTestMailMessage(
            MailMessage::make()
                ->subjectTemplate('Routed')
                ->textTemplate('Body'),
        );
        $channel->send(new NotificationTestNotifiable(['one@example.com', 'two@example.com']), $multi);

        self::assertSame(2, $transport->count());
        $routed = $transport->last();
        self::assertNotNull($routed);
        self::assertSame(['one@example.com', 'two@example.com'], array_map(
            static fn (Address $address): string => $address->email,
            $routed->to,
        ));

        $anonymous = (new AnonymousNotifiable())->route('mail', 'anonymous@example.com');
        $channel->send($anonymous, new NotificationTestMailMessage(
            MailMessage::make()
                ->subjectTemplate('Routed')
                ->textTemplate('Body'),
        ));
        self::assertSame(3, $transport->count());
        self::assertSame('anonymous@example.com', $transport->last()?->to[0]->email);
    }

    #[Test]
    public function mailChannelThrowsWhenNoRecipientsCanBeResolved(): void
    {
        $mailer = new Mailer(new MemoryTransport(), new Address('from@example.com'));
        $channel = new MailChannel($mailer);

        $this->expectException(NotificationException::class);
        $this->expectExceptionMessage('has no mail recipients');
        $channel->send(new NotificationTestNotifiable(null), new NotificationTestMail(['mail']));
    }

    #[Test]
    public function arrayChannelStoresRecordsAndCanBeCleared(): void
    {
        $channel = new ArrayChannel();
        $notifiable = new NotificationTestNotifiable('user@example.com');
        $notification = new NotificationTestMail(['array']);

        $channel->send($notifiable, $notification);

        self::assertSame(1, $channel->count());
        $last = $channel->last();
        self::assertNotNull($last);
        self::assertSame($notification, $last['notification']);
        self::assertSame(['type' => 'test', 'message' => 'Hello User'], $last['data']);

        $channel->clear();
        self::assertSame(0, $channel->count());
        self::assertNull($channel->last());
        self::assertSame([], $channel->records());
    }

    #[Test]
    public function databaseChannelUsesCallableAndStoreInterfaceSinks(): void
    {
        $notifiable = new NotificationTestNotifiable('user@example.com');
        $notification = new NotificationTestMail(['database']);

        $callableRecords = [];
        $callableChannel = new DatabaseChannel(
            static function (object $target, NotificationInterface $sent, array $data) use (&$callableRecords): void {
                $callableRecords[] = [$target, $sent, $data];
            },
        );
        $callableChannel->send($notifiable, $notification);

        self::assertCount(1, $callableRecords);
        self::assertSame($notifiable, $callableRecords[0][0]);
        self::assertSame($notification, $callableRecords[0][1]);
        self::assertSame(['type' => 'test', 'message' => 'Hello User'], $callableRecords[0][2]);

        $store = new class () implements NotificationStoreInterface {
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
        };
        $storeChannel = new DatabaseChannel($store);
        $storeChannel->send($notifiable, $notification);

        self::assertCount(1, $store->stored);
        self::assertSame($notifiable, $store->stored[0]['notifiable']);
        self::assertSame($notification, $store->stored[0]['notification']);
        self::assertSame(['type' => 'test', 'message' => 'Hello User'], $store->stored[0]['data']);
    }

    #[Test]
    public function isolatesChannelErrorsLogsThemAndThrowsAggregateException(): void
    {
        $memory = new MemoryChannel();
        $failing = new class () implements ChannelInterface {
            public function send(object $notifiable, NotificationInterface $notification): void
            {
                throw new RuntimeException('channel down');
            }
        };
        $logger = new NotificationTestLogger();
        $manager = new NotificationManager(
            [
                'failing' => $failing,
                'missing-not-used' => $memory,
                'memory' => $memory,
            ],
            logger: $logger,
        );
        $notifiable = new NotificationTestNotifiable('secret@example.com');
        $notification = new NotificationTestMail(['failing', 'unknown', 'memory']);

        try {
            $manager->send($notifiable, $notification);
            self::fail('Expected NotificationException');
        } catch (NotificationException $error) {
            self::assertStringContainsString('failed on channel(s)', $error->getMessage());
            self::assertStringContainsString('failing: channel down', $error->getMessage());
            self::assertStringContainsString("unknown: Notification channel 'unknown' is not registered", $error->getMessage());

            $failures = $error->failures();
            self::assertArrayHasKey('failing', $failures);
            self::assertInstanceOf(RuntimeException::class, $failures['failing']);
            self::assertArrayHasKey('unknown', $failures);
            self::assertInstanceOf(NotificationException::class, $failures['unknown']);
            self::assertSame($failures['failing'], $error->getPrevious());
        }

        // The healthy channel was still executed after failures.
        self::assertSame(1, $memory->count());
        self::assertCount(2, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
        self::assertSame('Notification channel failed', $logger->records[0]['message']);
        self::assertSame('failing', $logger->records[0]['context']['channel']);
        self::assertSame(NotificationTestMail::class, $logger->records[0]['context']['notification']);
        self::assertSame('channel down', $logger->records[0]['context']['message']);
        self::assertArrayNotHasKey('notifiable', $logger->records[0]['context']);
        self::assertStringNotContainsString('secret@example.com', json_encode($logger->records, JSON_THROW_ON_ERROR) ?: '');
    }

    #[Test]
    public function sendNowReturnsSuccessfullyWhenChannelsSucceed(): void
    {
        $memory = new MemoryChannel();
        $manager = new NotificationManager(['memory' => $memory]);
        $notifiable = new NotificationTestNotifiable('user@example.com');

        $manager->sendNow($notifiable, new NotificationTestMail(['memory']));

        self::assertSame(1, $memory->count());
    }

    #[Test]
    public function queuesNotificationsWithShouldQueueMarkerAndExplicitOptions(): void
    {
        $memory = new MemoryChannel();
        $adapter = new NotificationTestQueue();
        $manager = new NotificationManager(['memory' => $memory], $adapter);
        $notifiable = new NotificationTestNotifiable('user@example.com');
        $normal = new NotificationTestMail(['memory']);

        $manager->send($notifiable, $normal);
        self::assertSame(1, $memory->count());
        self::assertCount(0, $adapter->enqueued);

        $manager->send($notifiable, $normal, queue: true);
        self::assertCount(1, $adapter->enqueued);
        self::assertSame($notifiable, $adapter->enqueued[0]['notifiable']);
        self::assertSame($normal, $adapter->enqueued[0]['notification']);
        self::assertNull($adapter->enqueued[0]['delay']);
        self::assertSame(3, $adapter->enqueued[0]['maxAttempts']);
        self::assertSame(1, $memory->count());

        $queued = new NotificationTestQueued(['memory']);
        self::assertTrue(NotificationManager::shouldQueue($queued));
        self::assertFalse(NotificationManager::shouldQueue($normal));

        $manager->send($notifiable, $queued);
        self::assertCount(2, $adapter->enqueued);
        self::assertSame($queued, $adapter->enqueued[1]['notification']);
        self::assertNull($adapter->enqueued[1]['delay']);
        self::assertSame(5, $adapter->enqueued[1]['maxAttempts']);
        self::assertSame(1, $memory->count());

        $manager->sendLater($notifiable, $queued, 60, 7);
        self::assertSame(60, $adapter->enqueued[2]['delay']);
        self::assertSame(7, $adapter->enqueued[2]['maxAttempts']);

        $manager->queue($notifiable, $normal, 30);
        self::assertSame(30, $adapter->enqueued[3]['delay']);
        self::assertSame(3, $adapter->enqueued[3]['maxAttempts']);

        // Dequeued delivery executes channels synchronously regardless of marker.
        $manager->sendNow($notifiable, $queued);
        self::assertSame(2, $memory->count());
    }

    #[Test]
    public function detectsExternalShouldQueueMarkerByInterfaceName(): void
    {
        $memory = new MemoryChannel();
        $adapter = new NotificationTestQueue();
        $manager = new NotificationManager(['memory' => $memory], $adapter);
        $notification = new NotificationTestLegacyQueued(['memory']);

        self::assertTrue(NotificationManager::shouldQueue($notification));

        $manager->send(new NotificationTestNotifiable('user@example.com'), $notification);

        self::assertSame(0, $memory->count());
        self::assertCount(1, $adapter->enqueued);
        self::assertSame($notification, $adapter->enqueued[0]['notification']);
    }

    #[Test]
    public function callbackQueueAdapterReceivesEnqueueArguments(): void
    {
        $captured = [];
        $queue = new CallbackNotificationQueue(
            static function (
                object $notifiable,
                NotificationInterface $notification,
                ?int $delay,
                int $maxAttempts,
            ) use (&$captured): void {
                $captured[] = [$notifiable, $notification, $delay, $maxAttempts];
            },
        );
        $memory = new MemoryChannel();
        $manager = new NotificationManager(['memory' => $memory], $queue);
        $notifiable = new NotificationTestNotifiable('user@example.com');
        $notification = new NotificationTestMail(['memory']);

        $manager->sendLater($notifiable, $notification, 15);

        self::assertCount(1, $captured);
        self::assertSame($notifiable, $captured[0][0]);
        self::assertSame($notification, $captured[0][1]);
        self::assertSame(15, $captured[0][2]);
        self::assertSame(3, $captured[0][3]);
        self::assertSame(0, $memory->count());
    }

    #[Test]
    public function queueDeliveryRequiresAdapterAndValidOptions(): void
    {
        $notifiable = new NotificationTestNotifiable('user@example.com');
        $notification = new NotificationTestMail(['memory']);

        $withoutQueue = new NotificationManager(['memory' => new MemoryChannel()]);

        try {
            $withoutQueue->sendLater($notifiable, $notification);
            self::fail('Expected NotificationException');
        } catch (NotificationException $error) {
            self::assertStringContainsString('no queue adapter is configured', $error->getMessage());
        }

        $manager = new NotificationManager(['memory' => new MemoryChannel()], new NotificationTestQueue());

        try {
            $manager->sendLater($notifiable, $notification, -1);
            self::fail('Expected NotificationException');
        } catch (NotificationException $error) {
            self::assertStringContainsString('delay must not be negative', $error->getMessage());
        }

        try {
            $manager->sendLater($notifiable, $notification, null, 0);
            self::fail('Expected NotificationException');
        } catch (NotificationException $error) {
            self::assertStringContainsString('max attempts must be at least 1', $error->getMessage());
        }
    }

    #[Test]
    public function baseNotificationDefaultsAndManagerRegistryWork(): void
    {
        $base = new class () extends Notification {
        };

        self::assertSame(['mail'], $base->via(new NotificationTestNotifiable('user@example.com')));
        self::assertSame(3, $base->maxAttempts());
        self::assertSame([], $base->toArray(new NotificationTestNotifiable('user@example.com')));

        try {
            $base->toMail(new NotificationTestNotifiable('user@example.com'));
            self::fail('Expected NotificationException');
        } catch (NotificationException $error) {
            self::assertStringContainsString('does not implement toMail()', $error->getMessage());
        }

        $memory = new MemoryChannel();
        $queue = new NotificationTestQueue();
        $manager = new NotificationManager([], $queue);
        $manager->registerChannel('memory', $memory);

        self::assertTrue($manager->hasChannel('memory'));
        self::assertFalse($manager->hasChannel('mail'));
        self::assertSame($memory, $manager->channel('memory'));
        self::assertSame(['memory' => $memory], $manager->channels());
        self::assertSame($queue, $manager->queueAdapter());

        $this->expectException(NotificationException::class);
        $manager->channel('missing');
    }

    #[Test]
    public function rejectsInvalidManagerConfigurationAndChannelNames(): void
    {
        $cases = [
            [[' ' => new MemoryChannel()]],
            [[123 => new MemoryChannel()]],
            [['mail' => new class () implements Stringable {
                public function __toString(): string
                {
                    return 'invalid';
                }
            }]],
        ];

        foreach ($cases as $channels) {
            try {
                $this->newNotificationManager($channels);
                self::fail('Expected NotificationException');
            } catch (NotificationException) {
                self::addToAssertionCount(1);
            }
        }

        $manager = new NotificationManager(['memory' => new MemoryChannel()]);

        try {
            $manager->registerChannel('  ', new MemoryChannel());
            self::fail('Expected NotificationException');
        } catch (NotificationException) {
            self::addToAssertionCount(1);
        }

        $invalidVia = new class () extends Notification {
            /**
             * @return list<string>
             */
            public function via(object $notifiable): array
            {
                /** @var array<array-key, mixed> $channels */
                $channels = ['memory', 123];

                /** @var list<string> $channels */
                return $channels;
            }
        };

        try {
            $manager->sendNow(new NotificationTestNotifiable('user@example.com'), $invalidVia);
            self::fail('Expected NotificationException');
        } catch (NotificationException $error) {
            self::assertStringContainsString('channel name must be a non-empty string', $error->getMessage());
        }
    }

    private function newNotificationManager(mixed $channels): NotificationManager
    {
        return new NotificationManager($channels);
    }
}

final class NotificationTestNotifiable implements NotifiableInterface
{
    use Notifiable;

    /**
     * @param string|list<string>|null $email
     */
    public function __construct(
        private readonly string|array|null $email = 'user@example.com',
    ) {
    }

    protected function notificationRoute(string $channel, ?NotificationInterface $notification = null): mixed
    {
        if ($channel === 'mail') {
            return $this->email;
        }

        return null;
    }
}

final class NotificationTestMail extends Notification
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
            ->subjectTemplate('Hi {{ name }}')
            ->htmlTemplate('<p>Hello {{ name }}</p>')
            ->textTemplate('Hello {{ name }}')
            ->with('name', 'User');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['type' => 'test', 'message' => 'Hello User'];
    }
}

final class NotificationTestMailMessage extends Notification
{
    public function __construct(
        private readonly MailMessage $message,
    ) {
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->message;
    }
}

final class NotificationTestQueued extends Notification implements ShouldQueue
{
    /**
     * @param list<string> $channels
     */
    public function __construct(
        private readonly array $channels = ['memory'],
    ) {
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function maxAttempts(): int
    {
        return 5;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['queued' => true];
    }
}

final class NotificationTestLegacyQueued extends Notification implements LegacyShouldQueue
{
    /**
     * @param list<string> $channels
     */
    public function __construct(
        private readonly array $channels = ['memory'],
    ) {
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['legacy' => true];
    }
}

final class NotificationTestQueue implements NotificationQueueInterface
{
    /**
     * @var list<array{
     *     notifiable: object,
     *     notification: NotificationInterface,
     *     delay: ?int,
     *     maxAttempts: int,
     * }>
     */
    public array $enqueued = [];

    public function enqueue(
        object $notifiable,
        NotificationInterface $notification,
        ?int $delay = null,
        int $maxAttempts = 3,
    ): void {
        $this->enqueued[] = [
            'notifiable' => $notifiable,
            'notification' => $notification,
            'delay' => $delay,
            'maxAttempts' => $maxAttempts,
        ];
    }
}

final class NotificationTestLogger extends AbstractLogger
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
