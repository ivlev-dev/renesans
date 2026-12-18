<?php

declare(strict_types=1);

namespace Renesans\Observability\Health;

final readonly class HealthCheckResult
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        public HealthStatus $status,
        public string $message = '',
        public array $details = [],
        public ?float $duration = null,
    ) {
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function ok(string $message = 'ok', array $details = [], ?float $duration = null): self
    {
        return new self(HealthStatus::Ok, $message, $details, $duration);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function degraded(string $message = 'degraded', array $details = [], ?float $duration = null): self
    {
        return new self(HealthStatus::Degraded, $message, $details, $duration);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function fail(string $message = 'fail', array $details = [], ?float $duration = null): self
    {
        return new self(HealthStatus::Fail, $message, $details, $duration);
    }

    public function isOk(): bool
    {
        return $this->status === HealthStatus::Ok;
    }

    public function isDegraded(): bool
    {
        return $this->status === HealthStatus::Degraded;
    }

    public function isFail(): bool
    {
        return $this->status === HealthStatus::Fail;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $includeMessages = false, bool $includeDetails = false): array
    {
        $data = ['status' => $this->status->value];

        if ($includeMessages) {
            $data['message'] = $this->message;
        }

        if ($includeDetails) {
            if ($this->details !== []) {
                $data['details'] = $this->details;
            }

            if ($this->duration !== null) {
                $data['duration'] = $this->duration;
            }
        }

        return $data;
    }
}
