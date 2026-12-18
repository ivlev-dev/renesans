<?php

declare(strict_types=1);

namespace Renesans\Queue;

enum JobStatus: string
{
    case Done = 'done';
    case Released = 'released';
    case Failed = 'failed';
    case DeadLetter = 'dead_letter';
}
