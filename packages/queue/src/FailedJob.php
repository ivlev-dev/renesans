<?php

declare(strict_types=1);

namespace Renesans\Queue;

use Renesans\Queue\Exception\InvalidQueueMessageException;

final readonly class FailedJob
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $id,
        public string $queue,
        public string $jobClass,
        public array $payload,
        public int $attempts,
        public int $maxAttempts,
        public int $failedAt,
        public ?string $exceptionClass = null,
        public ?string $exceptionMessage = null,
        public int $createdAt = 0,
    ) {
    }

    public static function fromMessage(
        QueueMessage $message,
        int $failedAt,
        ?string $exceptionClass = null,
        ?string $exceptionMessage = null,
    ): self {
        return new self(
            id: $message->id,
            queue: $message->queue,
            jobClass: $message->jobClass,
            payload: $message->payload,
            attempts: $message->attempts,
            maxAttempts: $message->maxAttempts,
            failedAt: $failedAt,
            exceptionClass: $exceptionClass,
            exceptionMessage: $exceptionMessage,
            createdAt: $message->createdAt,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'queue' => $this->queue,
            'jobClass' => $this->jobClass,
            'payload' => $this->payload,
            'attempts' => $this->attempts,
            'maxAttempts' => $this->maxAttempts,
            'failedAt' => $this->failedAt,
            'exceptionClass' => $this->exceptionClass,
            'exceptionMessage' => $this->exceptionMessage,
            'createdAt' => $this->createdAt,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $payload = $data['payload'] ?? [];

        if (!is_array($payload)) {
            throw new InvalidQueueMessageException('Failed job payload must be an array');
        }

        /** @var array<string, mixed> $payload */
        $id = $data['id'] ?? null;
        $queue = $data['queue'] ?? null;
        $jobClass = $data['jobClass'] ?? null;

        if (!is_string($id) || !is_string($queue) || !is_string($jobClass)) {
            throw new InvalidQueueMessageException('Failed job id, queue and jobClass must be strings');
        }

        $exceptionClass = $data['exceptionClass'] ?? null;
        $exceptionMessage = $data['exceptionMessage'] ?? null;

        if ($exceptionClass !== null && !is_string($exceptionClass)) {
            throw new InvalidQueueMessageException('Failed job exceptionClass must be a string or null');
        }

        if ($exceptionMessage !== null && !is_string($exceptionMessage)) {
            throw new InvalidQueueMessageException('Failed job exceptionMessage must be a string or null');
        }

        return new self(
            id: $id,
            queue: $queue,
            jobClass: $jobClass,
            payload: $payload,
            attempts: self::requireInt($data, 'attempts', 0),
            maxAttempts: self::requireInt($data, 'maxAttempts', 1),
            failedAt: self::requireInt($data, 'failedAt', 0),
            exceptionClass: $exceptionClass,
            exceptionMessage: $exceptionMessage,
            createdAt: self::requireInt($data, 'createdAt', 0),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireInt(array $data, string $key, int $default): int
    {
        $value = $data[$key] ?? $default;

        if (!is_int($value)) {
            throw new InvalidQueueMessageException(sprintf('Failed job field "%s" must be an integer', $key));
        }

        return $value;
    }
}
