<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

use Io\Poll\Context;
use Io\Poll\Watcher;
use Time\Duration;

/**
 * @internal
 */
interface PollWaiter
{
    /**
     * @return list<Watcher>
     */
    public function wait(Context $context, ?Duration $timeout, ?int $maxEvents): array;
}
