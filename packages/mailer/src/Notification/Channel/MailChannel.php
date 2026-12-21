<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification\Channel;

use Renesans\Mailer\Address;
use Renesans\Mailer\Exception\NotificationException;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\MailMessage;
use Renesans\Mailer\Notification\ChannelInterface;
use Renesans\Mailer\Notification\NotifiableInterface;
use Renesans\Mailer\Notification\NotificationInterface;

final class MailChannel implements ChannelInterface
{
    public function __construct(
        private readonly Mailer $mailer,
    ) {
    }

    public function send(object $notifiable, NotificationInterface $notification): void
    {
        $message = $notification->toMail($notifiable);

        if (!$message->hasRecipients()) {
            if ($notifiable instanceof NotifiableInterface) {
                $route = $notifiable->routeNotificationFor('mail', $notification);

                if ($route === null) {
                    $route = $notifiable->routeNotificationFor('email', $notification);
                }

                self::addRoute($message, $route);
            }
        }

        if (!$message->hasRecipients()) {
            throw new NotificationException(sprintf(
                'Notification %s has no mail recipients for notifiable %s',
                $notification::class,
                $notifiable::class,
            ));
        }

        $this->mailer->sendTemplate($message);
    }

    private static function addRoute(MailMessage $message, mixed $route): void
    {
        if ($route === null) {
            return;
        }

        if (is_array($route)) {
            foreach ($route as $item) {
                self::addRoute($message, $item);
            }

            return;
        }

        if ($route instanceof Address) {
            $message->to($route);

            return;
        }

        if (is_string($route)) {
            $address = trim($route);

            if ($address === '') {
                return;
            }

            $message->to($address);

            return;
        }

        throw new NotificationException(sprintf(
            'Mail route for notifiable must be an email string, Address or list of them, %s given',
            get_debug_type($route),
        ));
    }
}
