<?php

declare(strict_types=1);

namespace Renesans\Observability\Health;

enum HealthStatus: string
{
    case Ok = 'ok';
    case Degraded = 'degraded';
    case Fail = 'fail';
}
