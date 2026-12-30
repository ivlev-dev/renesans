<?php

declare(strict_types=1);

namespace Renesans\Database\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\DriverInterface;
use Renesans\EventLoop\EventLoop;

final class StaleDriver implements DriverInterface
{
    public ?StaleConnection $connection = null;

    public function connect(ConnectionOptions $options, ?EventLoop $loop = null): ConnectionInterface
    {
        return $this->connection ??= new StaleConnection();
    }

    public function getName(): string
    {
        return 'fake';
    }
}
