<?php

declare(strict_types=1);

namespace App\Provider\Auth;

use App\Provider\ConfigHelper;
use App\Provider\OrmUserProvider;
use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\Auth\Rbac\Gate;
use Renesans\Auth\Rbac\AccessControl;
use Renesans\Auth\Rbac\AccessControlRegistryInterface;
use Renesans\Auth\Rbac\ConnectionAccessControlExecutor;
use Renesans\Auth\Rbac\DatabaseAccessControlRegistry;
use Renesans\Auth\Rbac\MutableAccessControlRegistryInterface;
use Renesans\Auth\Rbac\RevisionAwareAccessControlRegistryInterface;
use Renesans\Auth\UserInterface;
use Renesans\Auth\UserProviderInterface;
use Renesans\DI\Container;
use Renesans\Orm\EntityManager;

/**
 * Registers Identity auth services in the application container.
 */
final class IdentityRegistrar
{
    public function register(Application $app, Container $container, string $tablePrefix): void
    {
        $container->singleton(OrmUserProvider::class, static function () use ($container): OrmUserProvider {
            $entityManager = $container->get(EntityManager::class);

            if (!$entityManager instanceof EntityManager) {
                throw new InvalidArgumentException('EntityManager service is invalid.');
            }

            return new OrmUserProvider($entityManager);
        });
        $container->alias(UserProviderInterface::class, OrmUserProvider::class);

        $container->singleton(Gate::class, static function (): Gate {
            $gate = new Gate();
            $gate->define('profile.view', static fn (UserInterface $user): bool => true);
            $gate->define('api-tokens.manage', static fn (UserInterface $user): bool => true);
            $gate->define('admin.access', static fn (UserInterface $user): bool => in_array('admin', $user->getRoles(), true));

            return $gate;
        });

        $container->singleton(
            DatabaseAccessControlRegistry::class,
            static function () use ($container, $tablePrefix): DatabaseAccessControlRegistry {
                return new DatabaseAccessControlRegistry(
                    new ConnectionAccessControlExecutor(ConfigHelper::connection($container)),
                    $tablePrefix,
                );
            },
        );
        $container->alias(AccessControlRegistryInterface::class, DatabaseAccessControlRegistry::class);
        $container->alias(MutableAccessControlRegistryInterface::class, DatabaseAccessControlRegistry::class);
        $container->alias(RevisionAwareAccessControlRegistryInterface::class, DatabaseAccessControlRegistry::class);
        $container->singleton(AccessControl::class, static function () use ($container): AccessControl {
            $registry = $container->get(AccessControlRegistryInterface::class);

            if (!$registry instanceof AccessControlRegistryInterface) {
                throw new InvalidArgumentException('Access control registry service is invalid.');
            }

            return new AccessControl($registry);
        });
    }
}
