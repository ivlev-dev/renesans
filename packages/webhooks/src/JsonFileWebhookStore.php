<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use InvalidArgumentException;
use Renesans\Webhooks\Exception\InvalidWebhookEndpointException;
use Renesans\Webhooks\Exception\WebhookStoreException;
use Renesans\Webhooks\Internal\JournalFile;
use Renesans\Webhooks\Internal\JournalStore;

final class JsonFileWebhookStore implements WebhookStoreInterface
{
    public const int DEFAULT_MAX_ENDPOINTS = 10000;

    public const int DEFAULT_COMPACT_AFTER_OPS = 1000;

    private const int VERSION = 1;

    private readonly JournalStore $log;

    private readonly ?int $maxEndpoints;

    public function __construct(
        string $path,
        ?int $maxEndpoints = self::DEFAULT_MAX_ENDPOINTS,
        int $compactAfterOps = self::DEFAULT_COMPACT_AFTER_OPS,
    ) {
        if ($maxEndpoints !== null && $maxEndpoints < 1) {
            throw new InvalidArgumentException('Webhook endpoint store maxEndpoints must be positive');
        }

        if ($compactAfterOps < 1) {
            throw new InvalidArgumentException('Webhook endpoint store compaction threshold must be positive');
        }

        $this->maxEndpoints = $maxEndpoints;
        $this->log = new JournalStore(
            new JournalFile($path),
            'endpoints',
            self::decodeLegacyEndpoints(...),
            static function (mixed $value): mixed {
                if (!$value instanceof WebhookEndpoint) {
                    throw new WebhookStoreException('Invalid webhook endpoint in store');
                }

                return $value->toArray(true);
            },
            static function (mixed $value): mixed {
                if (!is_array($value)) {
                    throw new WebhookStoreException('Invalid webhook endpoint in store');
                }

                try {
                    /** @var array<array-key, mixed> $value */
                    return WebhookEndpoint::fromArray($value);
                } catch (InvalidWebhookEndpointException $error) {
                    throw new WebhookStoreException('Invalid webhook endpoint in store: ' . $error->getMessage(), 0, $error);
                }
            },
            $compactAfterOps,
        );
    }

    public function save(WebhookEndpoint $endpoint): void
    {
        $maxEndpoints = $this->maxEndpoints;

        $this->log->transact(static function (array &$state) use ($endpoint, $maxEndpoints): null {
            $state[$endpoint->id] = $endpoint;

            if ($maxEndpoints !== null && count($state) > $maxEndpoints) {
                $ordered = array_values(array_filter(
                    $state,
                    static fn (mixed $value): bool => $value instanceof WebhookEndpoint,
                ));
                usort($ordered, static function (WebhookEndpoint $a, WebhookEndpoint $b): int {
                    return [$a->updatedAt, $a->createdAt, $a->id] <=> [$b->updatedAt, $b->createdAt, $b->id];
                });

                foreach ($ordered as $candidate) {
                    if (count($state) <= $maxEndpoints) {
                        break;
                    }

                    unset($state[$candidate->id]);
                }
            }

            return null;
        });
    }

    public function find(string $id): ?WebhookEndpoint
    {
        $endpoint = $this->log->get($id);

        return $endpoint instanceof WebhookEndpoint ? $endpoint : null;
    }

    public function delete(string $id): bool
    {
        return $this->log->remove($id);
    }

    /**
     * @return list<WebhookEndpoint>
     */
    public function list(): array
    {
        $endpoints = [];

        foreach ($this->log->all() as $endpoint) {
            if ($endpoint instanceof WebhookEndpoint) {
                $endpoints[] = $endpoint;
            }
        }

        usort($endpoints, static fn (WebhookEndpoint $a, WebhookEndpoint $b): int => strcmp($a->id, $b->id));

        return $endpoints;
    }

    /**
     * @return list<WebhookEndpoint>
     */
    public function listByEvent(string $event): array
    {
        WebhookEventMatcher::assertValidEventName($event);

        $matched = [];

        foreach ($this->list() as $endpoint) {
            if ($endpoint->enabled && $endpoint->matchesEvent($event)) {
                $matched[] = $endpoint;
            }
        }

        return $matched;
    }

    public function compact(): void
    {
        $this->log->compact();
    }

    public function path(): string
    {
        return $this->log->path();
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<string, WebhookEndpoint>
     */
    private static function decodeLegacyEndpoints(array $data): array
    {
        if ($data === []) {
            return [];
        }

        $version = $data['version'] ?? null;
        $rawEndpoints = $data['endpoints'] ?? null;

        if ($version !== self::VERSION) {
            throw new WebhookStoreException('Unsupported webhook endpoint store version');
        }

        if (!is_array($rawEndpoints) || !array_is_list($rawEndpoints)) {
            throw new WebhookStoreException("Webhook endpoint store 'endpoints' must be a list");
        }

        $endpoints = [];

        foreach ($rawEndpoints as $rawEndpoint) {
            if (!is_array($rawEndpoint)) {
                throw new WebhookStoreException('Webhook endpoint store entry must be an object');
            }

            try {
                /** @var array<array-key, mixed> $rawEndpoint */
                $endpoint = WebhookEndpoint::fromArray($rawEndpoint);
            } catch (InvalidWebhookEndpointException $error) {
                throw new WebhookStoreException('Invalid webhook endpoint in store: ' . $error->getMessage(), 0, $error);
            }

            if (isset($endpoints[$endpoint->id])) {
                throw new WebhookStoreException('Duplicate webhook endpoint id in store: ' . $endpoint->id);
            }

            $endpoints[$endpoint->id] = $endpoint;
        }

        return $endpoints;
    }
}
