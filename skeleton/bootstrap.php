<?php

declare(strict_types=1);

use App\Provider\AppServiceProvider;
use Renesans\Application\Application;
use Renesans\Logger\LoggerServiceProvider;
use Renesans\Migrations\MigrationServiceProvider;
use Renesans\Orm\OrmServiceProvider;

$autoloadFiles = [
    __DIR__ . '/vendor/autoload.php',
    dirname(__DIR__) . '/vendor/autoload.php',
];

$autoloadLoaded = false;

foreach ($autoloadFiles as $autoloadFile) {
    if (is_file($autoloadFile)) {
        require_once $autoloadFile;
        $autoloadLoaded = true;

        break;
    }
}

if (!$autoloadLoaded) {
    throw new RuntimeException('Composer autoload.php not found. Run composer install in skeleton/ or in the monorepo root.');
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});

$app = Application::create(__DIR__);
$app->register(new LoggerServiceProvider());
$app->register(new OrmServiceProvider());
$app->register(new MigrationServiceProvider());
$app->register(new AppServiceProvider());

return $app;
