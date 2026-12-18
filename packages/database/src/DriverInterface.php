<?php

declare(strict_types=1);

namespace Renesans\Database;

use Renesans\EventLoop\EventLoop;

interface DriverInterface
{
    public function connect(ConnectionOptions $options, ?EventLoop $loop = null): ConnectionInterface;

    public function getName(): string;
}
