<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

use Io\Poll\Context;
use Time\Duration;

/**
 * @internal
 */
final class ContextPollWaiter implements PollWaiter
{
    public function wait(Context $context, ?Duration $timeout, ?int $maxEvents): array
    {
        return $context->wait($timeout, $maxEvents);
    }
}
