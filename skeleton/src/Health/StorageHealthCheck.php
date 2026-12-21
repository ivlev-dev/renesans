<?php

declare(strict_types=1);

namespace App\Health;

use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthCheckResult;
use Throwable;

final class StorageHealthCheck implements HealthCheckInterface
{
    public function __construct(
        private readonly string $directory,
    ) {
    }

    public function name(): string
    {
        return 'storage';
    }

    public function check(): HealthCheckResult
    {
        $startedAt = hrtime(true);

        try {
            if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
                return HealthCheckResult::fail('Storage directory is unavailable', [], $this->duration($startedAt));
            }

            if (!is_writable($this->directory)) {
                return HealthCheckResult::fail('Storage directory is not writable', [], $this->duration($startedAt));
            }

            return HealthCheckResult::ok('writable', [], $this->duration($startedAt));
        } catch (Throwable) {
            return HealthCheckResult::fail('Storage is unavailable', [], $this->duration($startedAt));
        }
    }

    private function duration(int $startedAt): float
    {
        return (hrtime(true) - $startedAt) / 1_000_000_000;
    }
}
