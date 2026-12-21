<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests\Support;

/**
 * Simulates a framework/application ShouldQueue marker without importing
 * renesans/queue (which renesans/mailer does not require).
 */
interface ShouldQueue
{
}
