<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use InvalidArgumentException;

final readonly class WebhookDeliveryRecord
{
    public function __construct(
        public string $deliveryId,
        public string $webhookId,
        public string $endpointId,
        public string $event,
        public string $payload,
        public int $attempts,
        public int $maxAttempts,
        public int $nextAttemptAt,
        public ?int $lastStatusCode,
        public ?string $lastError,
        public bool $terminal,
        public int $createdAt,
        public int $updatedAt,
        public ?string $lastResponseSnippet = null,
    ) {
        WebhookId::assertValid($deliveryId, 'Webhook delivery id');
        WebhookId::assertValid($webhookId, 'Webhook id');
        WebhookId::assertValid($endpointId, 'Webhook endpoint id');
        WebhookEventMatcher::assertValidEventName($event);

        if ($payload === '') {
            throw new InvalidArgumentException('Webhook delivery payload must not be empty');
        }

        if ($attempts < 0 || $attempts > $maxAttempts) {
            throw new InvalidArgumentException('Webhook delivery attempts must be between 0 and maxAttempts');
        }

        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Webhook delivery maxAttempts must be at least 1');
        }

        if ($nextAttemptAt < 0 || $createdAt < 0 || $updatedAt < 0) {
            throw new InvalidArgumentException('Webhook delivery timestamps must not be negative');
        }

        if ($lastStatusCode !== null && ($lastStatusCode < 100 || $lastStatusCode > 599)) {
            throw new InvalidArgumentException('Webhook delivery status code must be between 100 and 599');
        }

        if ($lastError !== null && strlen($lastError) > 2000) {
            throw new InvalidArgumentException('Webhook delivery error must not exceed 2000 characters');
        }

        if ($lastResponseSnippet !== null && strlen($lastResponseSnippet) > 4096) {
            throw new InvalidArgumentException('Webhook delivery response snippet must not exceed 4096 bytes');
        }
    }

    public function isDue(int $now): bool
    {
        return !$this->terminal && $this->nextAttemptAt <= $now;
    }

    public function withAttempt(
        int $attempts,
        int $nextAttemptAt,
        ?int $lastStatusCode,
        ?string $lastError,
        bool $terminal,
        int $updatedAt,
        ?string $lastResponseSnippet = null,
    ): self {
        return new self(
            deliveryId: $this->deliveryId,
            webhookId: $this->webhookId,
            endpointId: $this->endpointId,
            event: $this->event,
            payload: $this->payload,
            attempts: $attempts,
            maxAttempts: $this->maxAttempts,
            nextAttemptAt: $nextAttemptAt,
            lastStatusCode: $lastStatusCode,
            lastError: $lastError,
            terminal: $terminal,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt,
            lastResponseSnippet: $lastResponseSnippet,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'delivery_id' => $this->deliveryId,
            'webhook_id' => $this->webhookId,
            'endpoint_id' => $this->endpointId,
            'event' => $this->event,
            'payload' => $this->payload,
            'attempts' => $this->attempts,
            'max_attempts' => $this->maxAttempts,
            'next_attempt_at' => $this->nextAttemptAt,
            'last_status_code' => $this->lastStatusCode,
            'last_error' => $this->lastError,
            'terminal' => $this->terminal,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'last_response_snippet' => $this->lastResponseSnippet,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $lastStatusCode = $data['last_status_code'] ?? null;

        if ($lastStatusCode !== null && !is_int($lastStatusCode)) {
            throw new InvalidArgumentException('Webhook delivery last_status_code must be an integer or null');
        }

        $lastError = $data['last_error'] ?? null;

        if ($lastError !== null && !is_string($lastError)) {
            throw new InvalidArgumentException('Webhook delivery last_error must be a string or null');
        }

        $lastResponseSnippet = $data['last_response_snippet'] ?? null;

        if ($lastResponseSnippet !== null && !is_string($lastResponseSnippet)) {
            throw new InvalidArgumentException('Webhook delivery last_response_snippet must be a string or null');
        }

        return new self(
            deliveryId: self::requireString($data, 'delivery_id'),
            webhookId: self::requireString($data, 'webhook_id'),
            endpointId: self::requireString($data, 'endpoint_id'),
            event: self::requireString($data, 'event'),
            payload: self::requireString($data, 'payload'),
            attempts: self::requireInt($data, 'attempts'),
            maxAttempts: self::requireInt($data, 'max_attempts'),
            nextAttemptAt: self::requireInt($data, 'next_attempt_at'),
            lastStatusCode: $lastStatusCode,
            lastError: $lastError,
            terminal: self::requireBool($data, 'terminal'),
            createdAt: self::requireInt($data, 'created_at'),
            updatedAt: self::requireInt($data, 'updated_at'),
            lastResponseSnippet: $lastResponseSnippet,
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function requireString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf("Webhook delivery '%s' must be a string", $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function requireInt(array $data, string $key): int
    {
        $value = $data[$key] ?? null;

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf("Webhook delivery '%s' must be an integer", $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function requireBool(array $data, string $key): bool
    {
        $value = $data[$key] ?? null;

        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf("Webhook delivery '%s' must be a boolean", $key));
        }

        return $value;
    }
}
