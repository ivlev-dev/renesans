<?php

declare(strict_types=1);

namespace Renesans\DI\Tests\Fixtures;

use Renesans\DI\Attribute\Inject;

function fixture_function(LoggerInterface $logger, int $value = 7): string
{
    return 'function:' . $value;
}

function fixture_inject_function(#[Inject('custom.logger')] LoggerInterface $logger): LoggerInterface
{
    return $logger;
}
