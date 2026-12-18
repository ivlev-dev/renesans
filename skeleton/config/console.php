<?php

declare(strict_types=1);

use App\Command\HelloCommand;
use App\Command\ServeCommand;
use Renesans\Migrations\Command\MakeMigrationCommand;
use Renesans\Migrations\Command\MigrateCommand;
use Renesans\Migrations\Command\MigrateDiffCommand;
use Renesans\Migrations\Command\MigrateRollbackCommand;
use Renesans\Migrations\Command\MigrateStatusCommand;
use Renesans\Orm\Command\MakeEntityCommand;
use Renesans\Orm\Command\SchemaCreateCommand;
use Renesans\Orm\Command\SchemaDropCommand;

return [
    'commands' => [
        HelloCommand::class,
        ServeCommand::class,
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
