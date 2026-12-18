<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

final class ProxyHelper
{
    /** @var array<string, bool> */
    private static array $proxy = [];

    /** @var array<string, string> */
    private static array $entity = [];

    public static function isProxy(object|string $entity): bool
    {
        $class = is_object($entity) ? $entity::class : ltrim($entity, '\\');

        if (isset(self::$proxy[$class])) {
            return self::$proxy[$class];
        }

        if (!class_exists($class, false)) {
            return false;
        }

        return self::$proxy[$class] = method_exists($class, 'renesansProxyGetId')
            && property_exists($class, 'renesansProxyInitialized');
    }

    public static function proxyId(object $proxy): mixed
    {
        if (self::isProxy($proxy)) {
            $getter = [$proxy, 'renesansProxyGetId'];
            if (is_callable($getter)) {
                return $getter();
            }
        }

        return null;
    }

    public static function entityClass(object|string $entity): string
    {
        $class = is_object($entity) ? $entity::class : ltrim($entity, '\\');

        if (isset(self::$entity[$class])) {
            return self::$entity[$class];
        }

        if (self::isProxy($class)) {
            $parent = get_parent_class($class);

            if ($parent !== false) {
                return self::$entity[$class] = $parent;
            }
        }

        if (class_exists($class, false)) {
            return self::$entity[$class] = $class;
        }

        return $class;
    }

    public static function copyState(object $target, object $source, string $entityClass): void
    {
        ReflectionHelper::copyState($target, $source, $entityClass);
    }
}
