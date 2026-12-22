<?php

declare(strict_types=1);

namespace Renesans\Bindings\Events;

use Renesans\Events\ContainerCallableResolver;
use Renesans\Events\EventDispatcher;
use Renesans\Events\EventDispatcherInterface;
use Renesans\Events\EventSubscriberInterface;
use Renesans\Events\ListenerProviderInterface;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface as PsrListenerProviderInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Events\Exception\EventDispatcherException;
use Throwable;

final class EventServiceProvider implements ServiceProviderInterface
{
    /** @var \WeakMap<Application, list<string|EventSubscriberInterface>> */
    private \WeakMap $pendingSubscribers;

    /** @var \WeakMap<Application, true> */
    private \WeakMap $booted;

    public function __construct()
    {
        $this->pendingSubscribers = new \WeakMap();
        $this->booted = new \WeakMap();
    }

    public function register(Application $app): void
    {
        $listeners = $this->readListenersConfig($app);
        $subscribers = $this->readSubscribersConfig($app);
        $container = $app->getContainer();

        $container->singleton(EventDispatcher::class, static function (Application $app): EventDispatcher {
            return new EventDispatcher(new ContainerCallableResolver($app->getContainer()));
        });
        $container->alias(EventDispatcherInterface::class, EventDispatcher::class);
        $container->alias(ListenerProviderInterface::class, EventDispatcher::class);
        $container->alias(PsrEventDispatcherInterface::class, EventDispatcher::class);
        $container->alias(PsrListenerProviderInterface::class, EventDispatcher::class);

        $dispatcher = $app->get(EventDispatcher::class);

        if (!$dispatcher instanceof EventDispatcher) {
            throw new EventDispatcherException('Container service ' . EventDispatcher::class . ' is invalid');
        }

        $resolver = new ContainerCallableResolver($container);

        foreach ($listeners as [$event, $listener, $priority]) {
            $dispatcher->listen(
                $event,
                static function (object $event) use ($resolver, $listener): mixed {
                    $callable = $resolver->resolve($listener);

                    return $callable($event);
                },
                $priority,
            );
        }

        $this->pendingSubscribers[$app] = $subscribers;
    }

    public function boot(Application $app): void
    {
        if (isset($this->booted[$app]) || !isset($this->pendingSubscribers[$app])) {
            return;
        }

        $subscribers = $this->pendingSubscribers[$app];
        unset($this->pendingSubscribers[$app]);
        $dispatcher = $app->get(EventDispatcher::class);

        if (!$dispatcher instanceof EventDispatcher) {
            throw new EventDispatcherException('Container service ' . EventDispatcher::class . ' is invalid');
        }

        foreach ($subscribers as $subscriber) {
            if (\is_string($subscriber)) {
                $subscriber = self::resolveSubscriber($app, $subscriber);
            }

            $dispatcher->subscribe($subscriber);
        }

        $this->booted[$app] = true;
    }

    /**
     * @return list<array{string, callable|string, int}>
     */
    private function readListenersConfig(Application $app): array
    {
        $config = $this->readConfig($app);
        $listenersConfig = $config['listeners'] ?? [];

        if (!\is_array($listenersConfig)) {
            throw new EventDispatcherException("Configuration 'events.listeners' must be an array");
        }

        $listeners = [];

        foreach ($listenersConfig as $event => $spec) {
            if (!\is_string($event) || \trim($event) === '') {
                throw new EventDispatcherException('Event listener event name must be a non-empty string');
            }

            foreach (self::normalizeListenerSpec($spec, $event) as [$listener, $priority]) {
                $listeners[] = [$event, $listener, $priority];
            }
        }

        return $listeners;
    }

    /**
     * @return list<string|EventSubscriberInterface>
     */
    private function readSubscribersConfig(Application $app): array
    {
        $config = $this->readConfig($app);
        $subscribersConfig = $config['subscribers'] ?? [];

        if (!\is_array($subscribersConfig)) {
            throw new EventDispatcherException("Configuration 'events.subscribers' must be an array");
        }

        $subscribers = [];

        foreach ($subscribersConfig as $subscriber) {
            if (\is_string($subscriber)) {
                if (\trim($subscriber) === '') {
                    throw new EventDispatcherException('Event subscriber service id or class must not be empty');
                }

                $subscribers[] = $subscriber;

                continue;
            }

            if ($subscriber instanceof EventSubscriberInterface) {
                $subscribers[] = $subscriber;

                continue;
            }

            throw new EventDispatcherException(
                'Event subscribers must be class names, service ids or ' . EventSubscriberInterface::class . ' instances',
            );
        }

        return $subscribers;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function readConfig(Application $app): array
    {
        $config = $app->getConfig()->get('events');

        if ($config === null) {
            return [];
        }

        if (!\is_array($config)) {
            throw new EventDispatcherException("Configuration 'events' must be an array");
        }

        return $config;
    }

    /**
     * @return list<array{callable|string, int}>
     */
    private static function normalizeListenerSpec(mixed $spec, string $event): array
    {
        if (\is_string($spec)) {
            if (\trim($spec) === '') {
                throw new EventDispatcherException("Event listener for '{$event}' must not be empty");
            }

            return [[$spec, 0]];
        }

        if (\is_callable($spec)) {
            return [[$spec, 0]];
        }

        if (!\is_array($spec) || $spec === [] || !\array_is_list($spec)) {
            throw new EventDispatcherException("Invalid event listener for event '{$event}'");
        }

        if (self::isPriorityTuple($spec)) {
            return [[$spec[0], $spec[1]]];
        }

        $listeners = [];

        foreach ($spec as $entry) {
            if (\is_string($entry)) {
                if (\trim($entry) === '') {
                    throw new EventDispatcherException("Event listener for '{$event}' must not be empty");
                }

                $listeners[] = [$entry, 0];

                continue;
            }

            if (\is_callable($entry)) {
                $listeners[] = [$entry, 0];

                continue;
            }

            if (\is_array($entry) && !\is_callable($entry) && self::isPriorityTuple($entry)) {
                $listeners[] = [$entry[0], $entry[1]];

                continue;
            }

            throw new EventDispatcherException("Invalid event listener for event '{$event}'");
        }

        return $listeners;
    }

    /**
     * @param array<array-key, mixed> $tuple
     */
    private static function isPriorityTuple(array $tuple): bool
    {
        if (\count($tuple) !== 2 || !isset($tuple[0], $tuple[1]) || !\is_int($tuple[1])) {
            return false;
        }

        if (\is_string($tuple[0])) {
            return \trim($tuple[0]) !== '';
        }

        return \is_callable($tuple[0]);
    }

    private static function resolveSubscriber(Application $app, string $id): EventSubscriberInterface
    {
        $trimmed = \trim($id);
        $container = $app->getContainer();

        if ($trimmed === '' || !$container->has($trimmed)) {
            throw new EventDispatcherException("Event subscriber '{$id}' is not registered");
        }

        try {
            $subscriber = $container->get($trimmed);
        } catch (Throwable $error) {
            throw new EventDispatcherException(
                "Unable to resolve event subscriber '{$id}': " . $error->getMessage(),
                0,
                $error,
            );
        }

        if (!$subscriber instanceof EventSubscriberInterface) {
            throw new EventDispatcherException(
                "Event subscriber '{$id}' must implement " . EventSubscriberInterface::class,
            );
        }

        return $subscriber;
    }
}
