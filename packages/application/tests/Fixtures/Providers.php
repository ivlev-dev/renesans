<?php

declare(strict_types=1);

namespace Renesans\Application\Tests\Fixtures;

use Renesans\Application\AbstractServiceProvider;
use Renesans\Application\Application;
use Renesans\Application\Exception\ApplicationException;
use Renesans\Application\ServiceProviderInterface;
use RuntimeError;

final class RecordingProvider extends AbstractServiceProvider
{
    /** @var list<string> */
    public static array $events = [];

    /** @var array<string, mixed> */
    public static array $values = [];

    public function register(Application $app): void
    {
        self::$events[] = 'register:' . self::class;

        foreach (self::$values as $key => $value) {
            $app->getContainer()->value($key, $value);
        }
    }

    public function boot(Application $app): void
    {
        self::$events[] = 'boot:' . self::class;
    }
}

final class FirstProvider extends AbstractServiceProvider
{
    /** @var list<string> */
    public static array $events = [];

    public function register(Application $app): void
    {
        self::$events[] = 'first:register';
    }

    public function boot(Application $app): void
    {
        self::$events[] = 'first:boot';
    }
}

final class SecondProvider extends AbstractServiceProvider
{
    /** @var list<string> */
    public static array $events = [];

    public function register(Application $app): void
    {
        self::$events[] = 'second:register';
    }

    public function boot(Application $app): void
    {
        self::$events[] = 'second:boot';
    }
}

final class BootThrowingProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
    }

    public function boot(Application $app): void
    {
        throw new ApplicationException('boot failed');
    }
}

final class SignalProvider extends AbstractServiceProvider
{
    public function boot(Application $app): void
    {
        $app->getLoop()->delay(0.1, static function (): void {
            $pid = \getmypid();

            if ($pid !== false) {
                \posix_kill($pid, \SIGTERM);
            }
        });
    }
}

final class NotAProvider
{
}
