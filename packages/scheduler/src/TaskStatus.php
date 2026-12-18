<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

enum TaskStatus: string
{
    case Success = 'success';
    case Failed = 'failed';
    case Skipped = 'skipped';
    case Locked = 'locked';
}
