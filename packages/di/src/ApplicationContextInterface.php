<?php

declare(strict_types=1);

namespace Renesans\DI;

use Psr\Container\ContainerInterface;

/**
 * Минимальный контракт приложения, необходимый тестовым клиентам и интеграциям:
 * контейнер, конфигурация и управление жизненным циклом boot().
 */
interface ApplicationContextInterface extends ContainerInterface
{
    public function isBooted(): bool;

    public function boot(): void;

    public function config(string $key, mixed $default = null): mixed;
}
