<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

use InvalidArgumentException;

final readonly class AuditEvent
{
    /**
     * @var array<string, mixed>
     */
    public array $metadata;

    /**
     * @param array<array-key, mixed> $metadata
     */
    public function __construct(
        public int $timestamp,
        public ?string $actorId,
        public string $actorType,
        public string $action,
        public ?string $resource = null,
        public ?string $ip = null,
        public ?string $requestId = null,
        public string $outcome = AuditOutcome::SUCCESS,
        array $metadata = [],
    ) {
        if ($actorType === '' || str_contains($actorType, "\0")) {
            throw new InvalidArgumentException('Audit actor type must be a non-empty string without null bytes.');
        }

        if (trim($action) === '' || str_contains($action, "\0")) {
            throw new InvalidArgumentException('Audit action must be a non-empty string without null bytes.');
        }

        if ($outcome === '' || str_contains($outcome, "\0")) {
            throw new InvalidArgumentException('Audit outcome must be a non-empty string without null bytes.');
        }

        self::assertOptionalString($actorId, 'actor id');
        self::assertOptionalString($resource, 'resource');
        self::assertOptionalString($ip, 'ip');
        self::assertOptionalString($requestId, 'request id');

        if ($timestamp < 0) {
            throw new InvalidArgumentException('Audit timestamp must not be negative.');
        }

        $validatedMetadata = [];

        foreach ($metadata as $key => $value) {
            if (!is_string($key) || $key === '') {
                throw new InvalidArgumentException('Audit metadata keys must be non-empty strings.');
            }

            $validatedMetadata[$key] = $value;
        }

        $this->metadata = SensitiveDataMasker::maskMetadata($validatedMetadata);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function withMetadata(array $metadata): self
    {
        return new self(
            $this->timestamp,
            $this->actorId,
            $this->actorType,
            $this->action,
            $this->resource,
            $this->ip,
            $this->requestId,
            $this->outcome,
            array_replace($this->metadata, $metadata),
        );
    }


    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'timestamp' => $this->timestamp,
            'actor_id' => $this->actorId,
            'actor_type' => $this->actorType,
            'action' => $this->action,
            'resource' => $this->resource,
            'ip' => $this->ip,
            'request_id' => $this->requestId,
            'outcome' => $this->outcome,
            'metadata' => $this->metadata,
        ];
    }

    private static function assertOptionalString(?string $value, string $field): void
    {
        if ($value !== null && str_contains($value, "\0")) {
            throw new InvalidArgumentException(sprintf('Audit %s must not contain null bytes.', $field));
        }
    }
}
