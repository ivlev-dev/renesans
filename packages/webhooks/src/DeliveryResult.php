<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

final readonly class DeliveryResult
{
    public function __construct(
        public string $deliveryId,
        public string $webhookId,
        public string $endpointId,
        public string $event,
        public bool $success,
        public ?int $statusCode,
        public int $attempts,
        public int $maxAttempts,
        public float $durationMs,
        public ?string $error = null,
        public ?string $responseSnippet = null,
        public bool $retryable = false,
        public bool $terminal = true,
        public ?int $nextAttemptAt = null,
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->success;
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
            'success' => $this->success,
            'status_code' => $this->statusCode,
            'attempts' => $this->attempts,
            'max_attempts' => $this->maxAttempts,
            'duration_ms' => $this->durationMs,
            'error' => $this->error,
            'response_snippet' => $this->responseSnippet,
            'retryable' => $this->retryable,
            'terminal' => $this->terminal,
            'next_attempt_at' => $this->nextAttemptAt,
        ];
    }
}
