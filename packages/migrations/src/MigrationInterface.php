<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Database\ConnectionInterface;

interface MigrationInterface
{
    public function up(ConnectionInterface $connection): void;

    public function down(ConnectionInterface $connection): void;
}
