<?php

declare(strict_types=1);

namespace App\Health;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\CoroutineRunner;
use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthCheckResult;
use Throwable;

final class DatabaseHealthCheck implements HealthCheckInterface
{
    public function __construct(
        private readonly ConnectionInterface $connection,
    ) {
    }

    public function name(): string
    {
        return 'database';
    }

    public function check(): HealthCheckResult
    {
        $startedAt = hrtime(true);

        try {
            CoroutineRunner::run(function (): void {
                $this->connection->query('SELECT 1');
            });

            return HealthCheckResult::ok('connected', [], $this->duration($startedAt));
        } catch (Throwable) {
            return HealthCheckResult::fail('Database is unavailable', [], $this->duration($startedAt));
        }
    }

    private function duration(int $startedAt): float
    {
        return (hrtime(true) - $startedAt) / 1_000_000_000;
    }
}
