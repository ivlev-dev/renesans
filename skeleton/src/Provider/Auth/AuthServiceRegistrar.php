<?php

declare(strict_types=1);

namespace App\Provider\Auth;

use Renesans\Application\Application;
use Renesans\DI\Container;

/**
 * Registers the skeleton authentication stack as focused service groups.
 */
final class AuthServiceRegistrar
{
    public function register(Application $app, Container $container, string $tablePrefix): void
    {
        (new PasswordRegistrar())->register($app, $container);
        (new IdentityRegistrar())->register($app, $container, $tablePrefix);
        (new StorageRegistrar())->register($app, $container, $tablePrefix);
        (new SessionAuthRegistrar())->register($app, $container);
        (new PasswordResetRegistrar())->register($app, $container);
        (new TwoFactorRegistrar())->register($app, $container);
        (new PasskeyRegistrar())->register($app, $container);
    }
}
