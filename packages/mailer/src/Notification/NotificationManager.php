<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

use Psr\Log\LoggerInterface;
use Renesans\Mailer\Exception\NotificationException;
use Throwable;

/**
 * Dispatches notifications through registered channels.
 *
 * Error contract: all channels returned by `via()` are attempted independently.
 * A failing (or unknown) channel is logged and collected; after all channels
 * have been processed a single NotificationException is thrown with all failures
 * available through `failures()`. Queue adapter errors are propagated as-is.
 */
final class NotificationManager
{
    /**
     * @var array<string, ChannelInterface>
     */
    private array $channels = [];

    /**
     * @param array<array-key, mixed> $channels
     */
    public function __construct(
        array $channels = [],
        private readonly ?NotificationQueueInterface $queueAdapter = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        foreach ($channels as $name => $channel) {
            if (!is_string($name) || trim($name) === '') {
                throw new NotificationException('Notification channel name must be a non-empty string');
            }

            if (!$channel instanceof ChannelInterface) {
                throw new NotificationException(sprintf(
                    "Notification channel '%s' must implement %s",
                    $name,
                    ChannelInterface::class,
                ));
            }

            $this->channels[trim($name)] = $channel;
        }
    }

    public function registerChannel(string $name, ChannelInterface $channel): void
    {
        $normalized = trim($name);

        if ($normalized === '') {
            throw new NotificationException('Notification channel name must be a non-empty string');
        }

        $this->channels[$normalized] = $channel;
    }

    public function hasChannel(string $name): bool
    {
        return isset($this->channels[$name]);
    }

    public function channel(string $name): ChannelInterface
    {
        $channel = $this->channels[$name] ?? null;

        if ($channel === null) {
            throw new NotificationException(sprintf("Notification channel '%s' is not registered", $name));
        }

        return $channel;
    }

    /**
     * @return array<string, ChannelInterface>
     */
    public function channels(): array
    {
        return $this->channels;
    }

    public function queueAdapter(): ?NotificationQueueInterface
    {
        return $this->queueAdapter;
    }

    /**
     * Send the notification now, or enqueue it when ShouldQueue marker is used
     * or `$queue` is true.
     */
    public function send(object $notifiable, NotificationInterface $notification, bool $queue = false): void
    {
        if ($queue || self::shouldQueue($notification)) {
            $this->sendLater($notifiable, $notification);

            return;
        }

        $this->sendNow($notifiable, $notification);
    }

    /**
     * Deliver the notification synchronously regardless of ShouldQueue marker.
     */
    public function sendNow(object $notifiable, NotificationInterface $notification): void
    {
        $failures = [];

        foreach (self::normalizeChannelNames($notification->via($notifiable)) as $name) {
            $channel = $this->channels[$name] ?? null;

            if ($channel === null) {
                $error = new NotificationException(sprintf("Notification channel '%s' is not registered", $name));
                $this->logFailure($name, $notification, $error);
                $failures[$name] = $error;

                continue;
            }

            try {
                $channel->send($notifiable, $notification);
            } catch (Throwable $error) {
                $this->logFailure($name, $notification, $error);
                $failures[$name] = $error;
            }
        }

        if ($failures === []) {
            return;
        }

        $parts = [];

        foreach ($failures as $name => $error) {
            $parts[] = sprintf('%s: %s', $name, $error->getMessage());
        }

        throw new NotificationException(
            sprintf(
                'Notification %s failed on channel(s): %s',
                $notification::class,
                implode('; ', $parts),
            ),
            $failures,
            array_values($failures)[0],
        );
    }

    /**
     * Enqueue delivery through the configured NotificationQueueInterface adapter.
     * Retries are handled by the queue worker using `$maxAttempts`.
     */
    public function sendLater(
        object $notifiable,
        NotificationInterface $notification,
        ?int $delay = null,
        ?int $maxAttempts = null,
    ): void {
        if ($delay !== null && $delay < 0) {
            throw new NotificationException('Notification delay must not be negative');
        }

        $attempts = $maxAttempts ?? ($notification instanceof Notification ? $notification->maxAttempts() : 3);

        if ($attempts < 1) {
            throw new NotificationException('Notification max attempts must be at least 1');
        }

        if ($this->queueAdapter === null) {
            throw new NotificationException(sprintf(
                'Notification %s requires queue delivery but no queue adapter is configured',
                $notification::class,
            ));
        }

        $this->queueAdapter->enqueue($notifiable, $notification, $delay, $attempts);
    }

    public function queue(
        object $notifiable,
        NotificationInterface $notification,
        ?int $delay = null,
        ?int $maxAttempts = null,
    ): void {
        $this->sendLater($notifiable, $notification, $delay, $maxAttempts);
    }

    public static function shouldQueue(NotificationInterface $notification): bool
    {
        if ($notification instanceof ShouldQueue) {
            return true;
        }

        $interfaces = class_implements($notification);

        foreach (array_keys($interfaces) as $interface) {
            $position = strrpos($interface, '\\');
            $shortName = $position === false ? $interface : substr($interface, $position + 1);

            if ($shortName === 'ShouldQueue') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function normalizeChannelNames(mixed $channels): array
    {
        if (!is_array($channels)) {
            throw new NotificationException('Notification via() must return an array of channel names');
        }

        $names = [];

        foreach ($channels as $channel) {
            if (!is_string($channel) || trim($channel) === '') {
                throw new NotificationException('Notification channel name must be a non-empty string');
            }

            $names[] = trim($channel);
        }

        return $names;
    }

    private function logFailure(string $channel, NotificationInterface $notification, Throwable $error): void
    {
        $this->logger?->error('Notification channel failed', [
            'channel' => $channel,
            'notification' => $notification::class,
            'exception' => $error::class,
            'message' => $error->getMessage(),
        ]);
    }
}
