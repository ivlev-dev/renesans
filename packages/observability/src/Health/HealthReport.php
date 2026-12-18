<?php

declare(strict_types=1);

namespace Renesans\Observability\Health;

final readonly class HealthReport
{
    /**
     * @param array<string, HealthCheckResult> $checks
     */
    public function __construct(
        public HealthStatus $status,
        public array $checks,
    ) {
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
        $checks = [];

        if (!$includeMessages && !$includeDetails) {
            foreach ($this->checks as $name => $result) {
                $checks[$name] = ['status' => $result->status->value];
            }

            return [
                'status' => $this->status->value,
                'checks' => $checks,
            ];
        }

        foreach ($this->checks as $name => $result) {
            $data = ['status' => $result->status->value];

            if ($includeMessages) {
                $data['message'] = $result->message;
            }

            if ($includeDetails) {
                if ($result->details !== []) {
                    $data['details'] = $result->details;
                }

                if ($result->duration !== null) {
                    $data['duration'] = $result->duration;
                }
            }

            $checks[$name] = $data;
        }

        return [
            'status' => $this->status->value,
            'checks' => $checks,
        ];
    }
}
