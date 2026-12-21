<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Renesans\Webhooks\Exception\InvalidWebhookEndpointException;
use Renesans\Webhooks\Exception\WebhookStoreException;
use Renesans\Webhooks\Internal\AtomicJsonFile;

final class JsonFileWebhookStore implements WebhookStoreInterface
{
    private const int VERSION = 1;

    private readonly AtomicJsonFile $file;

    public function __construct(string $path)
    {
        $this->file = new AtomicJsonFile($path);
    }

    public function save(WebhookEndpoint $endpoint): void
    {
        $this->file->update(static function (array $data) use ($endpoint): array {
            $endpoints = self::decodeEndpoints($data);
            $endpoints[$endpoint->id] = $endpoint;

            return ['data' => self::encodeEndpoints($endpoints), 'result' => null];
        });
    }

    public function find(string $id): ?WebhookEndpoint
    {
        return self::decodeEndpoints($this->file->read())[$id] ?? null;
    }

    public function delete(string $id): bool
    {
        $result = $this->file->update(static function (array $data) use ($id): array {
            $endpoints = self::decodeEndpoints($data);

            if (!isset($endpoints[$id])) {
                return ['data' => self::encodeEndpoints($endpoints), 'result' => false];
            }

            unset($endpoints[$id]);

            return ['data' => self::encodeEndpoints($endpoints), 'result' => true];
        });

        return $result === true;
    }

    /**
     * @return list<WebhookEndpoint>
     */
    public function list(): array
    {
        $endpoints = array_values(self::decodeEndpoints($this->file->read()));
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

    public function path(): string
    {
        return $this->file->path();
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<string, WebhookEndpoint>
     */
    private static function decodeEndpoints(array $data): array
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

    /**
     * @param array<string, WebhookEndpoint> $endpoints
     * @return array<string, mixed>
     */
    private static function encodeEndpoints(array $endpoints): array
    {
        ksort($endpoints, SORT_STRING);

        $list = [];

        foreach ($endpoints as $endpoint) {
            $list[] = $endpoint->toArray(true);
        }

        return ['version' => self::VERSION, 'endpoints' => $list];
    }
}
