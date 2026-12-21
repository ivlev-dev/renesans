<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

/**
 * Minimal routing helper. Use it in a class implementing NotifiableInterface
 * and override `routeNotificationForMail()` or `notificationRoute()`.
 */
trait Notifiable
{
    /**
     * @return string|list<string>|null
     */
    public function routeNotificationForMail(?NotificationInterface $notification = null): string|array|null
    {
        $route = $this->notificationRoute('mail', $notification);

        if (is_string($route)) {
            return $route;
        }

        if (!is_array($route)) {
            return null;
        }

        $addresses = [];

        foreach ($route as $address) {
            if (!is_string($address)) {
                return null;
            }

            $addresses[] = $address;
        }

        return $addresses;
    }

    public function routeNotificationFor(string $channel, ?NotificationInterface $notification = null): mixed
    {
        return match ($channel) {
            'mail', 'email' => $this->routeNotificationForMail($notification),
            default => $this->notificationRoute($channel, $notification),
        };
    }

    /**
     * Override to return channel routes for channels other than mail.
     */
    protected function notificationRoute(string $channel, ?NotificationInterface $notification = null): mixed
    {
        return null;
    }
}
