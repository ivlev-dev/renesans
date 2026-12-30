<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

use InvalidArgumentException;

final readonly class AuditEvent
{
    private const int MAX_ACTOR_TYPE_LENGTH = 255;
    private const int MAX_ACTION_LENGTH = 255;
    private const int MAX_OUTCOME_LENGTH = 64;
    private const int MAX_ACTOR_ID_LENGTH = 255;
    private const int MAX_RESOURCE_LENGTH = 1024;
    private const int MAX_IP_LENGTH = 64;
    private const int MAX_REQUEST_ID_LENGTH = 128;

    private const string CONTROL_CHARS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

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
        if ($actorType === '' || trim($actorType) === '' || self::hasControlChars($actorType)) {
            throw new InvalidArgumentException('Audit actor type must be a non-empty string without control characters.');
        }

        if (strlen($actorType) > self::MAX_ACTOR_TYPE_LENGTH) {
            throw new InvalidArgumentException('Audit actor type is too long.');
        }

        if (trim($action) === '' || self::hasControlChars($action)) {
            throw new InvalidArgumentException('Audit action must be a non-empty string without control characters.');
        }

        if (strlen($action) > self::MAX_ACTION_LENGTH) {
            throw new InvalidArgumentException('Audit action is too long.');
        }

        if ($outcome === '' || trim($outcome) === '' || self::hasControlChars($outcome)) {
            throw new InvalidArgumentException('Audit outcome must be a non-empty string without control characters.');
        }

        if (strlen($outcome) > self::MAX_OUTCOME_LENGTH) {
            throw new InvalidArgumentException('Audit outcome is too long.');
        }

        self::assertOptionalString($actorId, 'actor id', self::MAX_ACTOR_ID_LENGTH);
        self::assertOptionalString($resource, 'resource', self::MAX_RESOURCE_LENGTH);
        self::assertOptionalString($ip, 'ip', self::MAX_IP_LENGTH);
        self::assertOptionalString($requestId, 'request id', self::MAX_REQUEST_ID_LENGTH);

        if ($timestamp < 0) {
            throw new InvalidArgumentException('Audit timestamp must not be negative.');
        }

        $validatedMetadata = [];

        foreach ($metadata as $key => $value) {
            if (!is_string($key) || $key === '') {
                throw new InvalidArgumentException('Audit metadata keys must be non-empty strings.');
            }

            if (self::hasControlChars($key)) {
                throw new InvalidArgumentException('Audit metadata keys must not contain control characters.');
            }

            if (strlen($key) > self::MAX_RESOURCE_LENGTH) {
                throw new InvalidArgumentException('Audit metadata keys are too long.');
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

    private static function assertOptionalString(?string $value, string $field, int $maxLength): void
    {
        if ($value === null) {
            return;
        }

        if (self::hasControlChars($value)) {
            throw new InvalidArgumentException(sprintf('Audit %s must not contain control characters.', $field));
        }

        if (strlen($value) > $maxLength) {
            throw new InvalidArgumentException(sprintf('Audit %s is too long.', $field));
        }
    }

    private static function hasControlChars(string $value): bool
    {
        return strcspn($value, self::CONTROL_CHARS) !== strlen($value);
    }
}
