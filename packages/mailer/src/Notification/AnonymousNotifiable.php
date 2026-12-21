<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

/**
 * Ad-hoc notifiable with explicit routes, useful for one-off notifications:
 *
 *     $manager->send((new AnonymousNotifiable())->route('mail', 'user@example.com'), $notification);
 */
final class AnonymousNotifiable implements NotifiableInterface
{
    use Notifiable;

    /**
     * @var array<string, mixed>
     */
    private array $routes = [];

    public function route(string $channel, mixed $route): self
    {
        $this->routes[$channel] = $route;

        return $this;
    }

    protected function notificationRoute(string $channel, ?NotificationInterface $notification = null): mixed
    {
        if ($channel === 'mail') {
            return $this->routes['mail'] ?? $this->routes['email'] ?? null;
        }

        return $this->routes[$channel] ?? null;
    }
}
