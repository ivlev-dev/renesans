<?php

declare(strict_types=1);

namespace Renesans\Observability\Health;

use InvalidArgumentException;
use Throwable;

final class HealthRegistry
{
    /**
     * @var array<string, HealthCheckInterface>
     */
    private array $checks = [];

    public function register(HealthCheckInterface $check): self
    {
        $name = trim($check->name());

        if ($name === '') {
            throw new InvalidArgumentException('Health check name must not be empty');
        }

        if (isset($this->checks[$name])) {
            throw new InvalidArgumentException("Health check '$name' is already registered");
        }

        $this->checks[$name] = $check;

        return $this;
    }

    /**
     * @return list<HealthCheckInterface>
     */
    public function checks(): array
    {
        return array_values($this->checks);
    }

    public function runAll(): HealthReport
    {
        $results = [];
        $status = HealthStatus::Ok;

        foreach ($this->checks as $name => $check) {
            try {
                $result = $check->check();
            } catch (Throwable) {
                $result = HealthCheckResult::fail('Health check failed');
            }

            $results[$name] = $result;

            if ($result->status === HealthStatus::Fail) {
                $status = HealthStatus::Fail;
            } elseif ($result->status === HealthStatus::Degraded && $status === HealthStatus::Ok) {
                $status = HealthStatus::Degraded;
            }
        }

        return new HealthReport($status, $results);
    }
}
