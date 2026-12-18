<?php

declare(strict_types=1);

namespace Renesans\Observability\Health;

interface HealthCheckInterface
{
    public function name(): string;

    public function check(): HealthCheckResult;
}
