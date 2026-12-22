<?php

declare(strict_types=1);

use Renesans\Bindings\Migrations\Command\MakeMigrationCommand;
use Renesans\Bindings\Migrations\Command\MigrateCommand;
use Renesans\Bindings\Migrations\Command\MigrateDiffCommand;
use Renesans\Bindings\Migrations\Command\MigrateRollbackCommand;
use Renesans\Bindings\Migrations\Command\MigrateStatusCommand;
use Renesans\Bindings\Orm\Command\MakeEntityCommand;
use Renesans\Bindings\Orm\Command\SchemaCreateCommand;
use Renesans\Bindings\Orm\Command\SchemaDropCommand;

return [
    'commands' => [
        MigrateCommand::class,
        MigrateRollbackCommand::class,
        MigrateStatusCommand::class,
        MigrateDiffCommand::class,
        MakeMigrationCommand::class,
        SchemaCreateCommand::class,
        SchemaDropCommand::class,
        MakeEntityCommand::class,
    ],
];
