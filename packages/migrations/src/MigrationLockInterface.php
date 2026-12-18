<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Database\ConnectionInterface;

interface MigrationLockInterface
{
    public function acquire(ConnectionInterface $connection, string $key): void;

    public function release(ConnectionInterface $connection, string $key): void;
}
