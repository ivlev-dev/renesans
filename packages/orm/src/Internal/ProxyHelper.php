<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

final class ProxyHelper
{
    private const int CACHE_LIMIT = 1024;

    /** @var array<string, bool> */
    private static array $proxy = [];

    /** @var array<string, string> */
    private static array $entity = [];

    public static function reset(): void
    {
        self::$proxy = [];
        self::$entity = [];
    }

    public static function isProxy(object|string $entity): bool
    {
        $class = is_object($entity) ? $entity::class : ltrim($entity, '\\');

        if (isset(self::$proxy[$class])) {
            return self::$proxy[$class];
        }

        if (!class_exists($class, false)) {
            return false;
        }

        if (count(self::$proxy) >= self::CACHE_LIMIT) {
            unset(self::$proxy[array_key_first(self::$proxy)]);
        }

        return self::$proxy[$class] = method_exists($class, 'renesansProxyGetId')
            && property_exists($class, 'renesansProxyInitialized');
    }

    public static function isInitialized(object $proxy): bool
    {
        if (!self::isProxy($proxy)) {
            return true;
        }

        $checker = [$proxy, 'renesansProxyIsInitialized'];

        if (is_callable($checker)) {
            return (bool) $checker();
        }

        return false;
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
                if (count(self::$entity) >= self::CACHE_LIMIT) {
                    unset(self::$entity[array_key_first(self::$entity)]);
                }

                return self::$entity[$class] = $parent;
            }
        }

        if (class_exists($class, false)) {
            if (count(self::$entity) >= self::CACHE_LIMIT) {
                unset(self::$entity[array_key_first(self::$entity)]);
            }

            return self::$entity[$class] = $class;
        }

        return $class;
    }

    public static function copyState(object $target, object $source, string $entityClass): void
    {
        ReflectionHelper::copyState($target, $source, $entityClass);
    }
}
