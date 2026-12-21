<?php

declare(strict_types=1);

use App\Provider\AppServiceProvider;
use Renesans\Application\Application;
use Renesans\Config\ConfigCache;
use Renesans\Csrf\CsrfServiceProvider;
use Renesans\Logger\LoggerServiceProvider;
use Renesans\Mailer\MailerServiceProvider;
use Renesans\Migrations\MigrationServiceProvider;
use Renesans\Observability\ObservabilityServiceProvider;
use Renesans\Orm\OrmServiceProvider;
use Renesans\RateLimit\RateLimitServiceProvider;
use Renesans\Security\SecurityServiceProvider;
use Renesans\Session\SessionServiceProvider;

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

$config = null;
$cachePath = ConfigCache::defaultPath(__DIR__);

if (is_file($cachePath)) {
    try {
        $config = ConfigCache::loadIfFresh($cachePath, __DIR__ . '/config');
    } catch (Throwable) {
        $config = null;
    }
}

$app = $config !== null ? new Application(__DIR__, $config) : Application::create(__DIR__);
$app->register(new LoggerServiceProvider());
$app->register(new SessionServiceProvider());
$app->register(new SecurityServiceProvider());
$app->register(new CsrfServiceProvider());
$app->register(new RateLimitServiceProvider());
$app->register(new MailerServiceProvider());
$app->register(new ObservabilityServiceProvider());
$app->register(new OrmServiceProvider());
$app->register(new MigrationServiceProvider());
$app->register(new AppServiceProvider());

return $app;
