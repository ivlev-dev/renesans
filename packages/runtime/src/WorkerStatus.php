<?php

declare(strict_types=1);

namespace Renesans\Runtime;

enum WorkerStatus: string
{
    case Starting = 'starting';
    case Ready = 'ready';
    case Stopping = 'stopping';
    case Exited = 'exited';
}
