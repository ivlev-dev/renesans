<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\DriverInterface;
use Renesans\EventLoop\EventLoop;

final class MysqlDriver implements DriverInterface
{
    public function connect(ConnectionOptions $options, ?EventLoop $loop = null): ConnectionInterface
    {
        return CoroutineRunner::run(
            static fn (): ConnectionInterface => MysqlConnection::connect($options, $loop),
            $loop,
        );
    }

    public function getName(): string
    {
        return 'mysql';
    }
}
