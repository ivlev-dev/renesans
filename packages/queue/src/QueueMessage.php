<?php

declare(strict_types=1);

namespace Renesans\Queue;

use InvalidArgumentException;
use Renesans\Queue\Exception\InvalidQueueMessageException;

final readonly class QueueMessage
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $id,
        public string $queue,
        public string $jobClass,
        public array $payload = [],
        public int $attempts = 0,
        public int $maxAttempts = 3,
        public int $availableAt = 0,
        public int $createdAt = 0,
        public ?float $timeout = null,
        public ?string $uniqueId = null,
        public ?string $reservationToken = null,
    ) {
        if (trim($this->id) === '') {
            throw new InvalidArgumentException('Queue message id must not be empty');
        }

        if (trim($this->queue) === '') {
            throw new InvalidArgumentException('Queue message queue must not be empty');
        }

        if (trim($this->jobClass) === '') {
            throw new InvalidArgumentException('Queue message job class must not be empty');
        }

        if ($this->attempts < 0) {
            throw new InvalidArgumentException('Queue message attempts must not be negative');
        }

        if ($this->maxAttempts < 1) {
            throw new InvalidArgumentException('Queue message max attempts must be at least 1');
        }

        if ($this->timeout !== null && (!is_finite($this->timeout) || $this->timeout <= 0.0)) {
            throw new InvalidArgumentException('Queue message timeout must be a positive finite number');
        }
    }

    public static function generateId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-'
            . substr($hex, 8, 4) . '-'
            . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-'
            . substr($hex, 20, 12);
    }

    public function withAttempts(int $attempts): self
    {
        return new self(
            id: $this->id,
            queue: $this->queue,
            jobClass: $this->jobClass,
            payload: $this->payload,
            attempts: $attempts,
            maxAttempts: $this->maxAttempts,
            availableAt: $this->availableAt,
            createdAt: $this->createdAt,
            timeout: $this->timeout,
            uniqueId: $this->uniqueId,
            reservationToken: $this->reservationToken,
        );
    }

    public function withReservationToken(?string $reservationToken): self
    {
        return new self(
            id: $this->id,
            queue: $this->queue,
            jobClass: $this->jobClass,
            payload: $this->payload,
            attempts: $this->attempts,
            maxAttempts: $this->maxAttempts,
            availableAt: $this->availableAt,
            createdAt: $this->createdAt,
            timeout: $this->timeout,
            uniqueId: $this->uniqueId,
            reservationToken: $reservationToken,
        );
    }

    public function withAvailableAt(int $availableAt): self
    {
        return new self(
            id: $this->id,
            queue: $this->queue,
            jobClass: $this->jobClass,
            payload: $this->payload,
            attempts: $this->attempts,
            maxAttempts: $this->maxAttempts,
            availableAt: $availableAt,
            createdAt: $this->createdAt,
            timeout: $this->timeout,
            uniqueId: $this->uniqueId,
            reservationToken: $this->reservationToken,
        );
    }

    public function withQueue(string $queue): self
    {
        return new self(
            id: $this->id,
            queue: $queue,
            jobClass: $this->jobClass,
            payload: $this->payload,
            attempts: $this->attempts,
            maxAttempts: $this->maxAttempts,
            availableAt: $this->availableAt,
            createdAt: $this->createdAt,
            timeout: $this->timeout,
            uniqueId: $this->uniqueId,
            reservationToken: $this->reservationToken,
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
            'availableAt' => $this->availableAt,
            'createdAt' => $this->createdAt,
            'timeout' => $this->timeout,
            'uniqueId' => $this->uniqueId,
            'reservationToken' => $this->reservationToken,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $payload = $data['payload'] ?? [];

        if (!is_array($payload)) {
            throw new InvalidQueueMessageException('Queue message payload must be an array');
        }

        /** @var array<string, mixed> $payload */
        $timeout = $data['timeout'] ?? null;

        if ($timeout !== null && !is_int($timeout) && !is_float($timeout)) {
            throw new InvalidQueueMessageException('Queue message timeout must be numeric or null');
        }

        $uniqueId = $data['uniqueId'] ?? null;

        if ($uniqueId !== null && !is_string($uniqueId)) {
            throw new InvalidQueueMessageException('Queue message uniqueId must be a string or null');
        }

        $reservationToken = $data['reservationToken'] ?? null;

        if ($reservationToken !== null && !is_string($reservationToken)) {
            throw new InvalidQueueMessageException('Queue message reservationToken must be a string or null');
        }

        if ($reservationToken === '') {
            $reservationToken = null;
        }

        return new self(
            id: self::requireString($data, 'id'),
            queue: self::requireString($data, 'queue'),
            jobClass: self::requireString($data, 'jobClass'),
            payload: $payload,
            attempts: self::requireInt($data, 'attempts', 0),
            maxAttempts: self::requireInt($data, 'maxAttempts', 3),
            availableAt: self::requireInt($data, 'availableAt', 0),
            createdAt: self::requireInt($data, 'createdAt', 0),
            timeout: $timeout === null ? null : (float) $timeout,
            uniqueId: $uniqueId,
            reservationToken: $reservationToken,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (!is_string($value)) {
            throw new InvalidQueueMessageException(sprintf('Queue message field "%s" must be a string', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireInt(array $data, string $key, int $default): int
    {
        $value = $data[$key] ?? $default;

        if (!is_int($value)) {
            throw new InvalidQueueMessageException(sprintf('Queue message field "%s" must be an integer', $key));
        }

        return $value;
    }
}
