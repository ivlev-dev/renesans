<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Closure;
use InvalidArgumentException;
use Renesans\Webhooks\Exception\WebhookException;

/**
 * Adapter for dispatching Renesans\Events (or any object event) to webhook subscribers
 * without a hard dependency on the events package.
 */
final class WebhookEventBridge
{
    /**
     * @var (Closure(object): mixed)|null
     */
    private readonly ?Closure $extractor;

    /**
     * @param (callable(object): mixed)|null $extractor
     */
    public function __construct(
        private readonly WebhookDispatcher $dispatcher,
        ?callable $extractor = null,
    ) {
        if ($extractor === null) {
            $this->extractor = null;
        } else {
            $closure = Closure::fromCallable($extractor);
            $this->extractor = $closure;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     * @return list<DeliveryResult>
     */
    public function dispatchForEvent(string $event, array $data = [], array $options = []): array
    {
        return $this->dispatcher->dispatch($event, $data, $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return list<DeliveryResult>
     */
    public function __invoke(object $event, array $options = []): array
    {
        [$name, $data] = $this->extract($event);

        return $this->dispatcher->dispatch($name, $data, $options);
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function extract(object $event): array
    {
        if ($this->extractor !== null) {
            $extracted = ($this->extractor)($event);

            if (
                !is_array($extracted)
                || !array_key_exists(0, $extracted)
                || !array_key_exists(1, $extracted)
                || !is_string($extracted[0])
                || !is_array($extracted[1])
            ) {
                throw new InvalidArgumentException('Webhook event extractor must return [string $eventName, array $data]');
            }

            /** @var array<array-key, mixed> $extractedData */
            $extractedData = $extracted[1];

            return [$extracted[0], self::normalizeData($extractedData)];
        }

        $name = null;

        if (method_exists($event, 'name')) {
            $resolved = call_user_func([$event, 'name']);

            if (!is_string($resolved) || trim($resolved) === '') {
                throw new WebhookException('Event name() must return a non-empty string');
            }

            $name = $resolved;
        } else {
            $name = $event::class;
        }

        $data = [];

        if (method_exists($event, 'payload')) {
            $resolved = call_user_func([$event, 'payload']);

            if (!is_array($resolved)) {
                throw new WebhookException('Event payload() must return an array');
            }

            $data = $resolved;
        } else {
            $data = get_object_vars($event);
        }

        return [$name, self::normalizeData($data)];
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>
     */
    private static function normalizeData(array $data): array
    {
        $normalized = [];

        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Webhook event payload keys must be strings');
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }
}
