<?php

declare(strict_types=1);

use App\Command\ConfigCacheCommand;
use App\Command\ConfigClearCommand;
use App\Command\HelloCommand;
use App\Command\ServeCommand;
use Renesans\Bindings\Console\Command\AboutCommand;
use Renesans\Bindings\Console\Command\MakeCommandCommand;
use Renesans\Bindings\Console\Command\MakeControllerCommand;
use Renesans\Bindings\Console\Command\MakeMiddlewareCommand;
use Renesans\Bindings\Console\Command\MakeProviderCommand;
use Renesans\Bindings\Console\Command\MakeRequestCommand;
use Renesans\Bindings\Console\Command\MakeTestCommand;
use Renesans\Bindings\Console\Command\RouteListCommand;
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
        'path' => 'storage/cache/config.json',
    ],
];
