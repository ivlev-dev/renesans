<?php

declare(strict_types=1);

use App\Command\ConfigCacheCommand;
use App\Command\ConfigClearCommand;
use App\Command\HelloCommand;
use App\Command\ServeCommand;
use Renesans\Console\Command\AboutCommand;
use Renesans\Console\Command\MakeCommandCommand;
use Renesans\Console\Command\MakeControllerCommand;
use Renesans\Console\Command\MakeMiddlewareCommand;
use Renesans\Console\Command\MakeProviderCommand;
use Renesans\Console\Command\MakeRequestCommand;
use Renesans\Console\Command\MakeTestCommand;
use Renesans\Console\Command\RouteListCommand;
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
        AboutCommand::class,
        RouteListCommand::class,
        ConfigCacheCommand::class,
        ConfigClearCommand::class,
        MakeControllerCommand::class,
        MakeProviderCommand::class,
        MakeMiddlewareCommand::class,
        MakeTestCommand::class,
        MakeRequestCommand::class,
        MakeCommandCommand::class,
        MigrateCommand::class,
        MigrateRollbackCommand::class,
        MigrateStatusCommand::class,
        MigrateDiffCommand::class,
        MakeMigrationCommand::class,
        SchemaCreateCommand::class,
        SchemaDropCommand::class,
        MakeEntityCommand::class,
    ],
    'generators' => [
        'controller' => [
            'path' => 'src/Controller',
            'namespace' => 'App\\Controller',
        ],
        'provider' => [
            'path' => 'src/Provider',
            'namespace' => 'App\\Provider',
        ],
        'middleware' => [
            'path' => 'src/Http/Middleware',
            'namespace' => 'App\\Http\\Middleware',
        ],
        'request' => [
            'path' => 'src/Http/Request',
            'namespace' => 'App\\Http\\Request',
        ],
        'test' => [
            'path' => 'tests',
            'namespace' => 'Skeleton\\Tests',
        ],
        'command' => [
            'path' => 'src/Command',
            'namespace' => 'App\\Command',
        ],
    ],
    'config_cache' => [
        'path' => 'storage/cache/config.php',
    ],
];
