<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

final class NamingStrategy
{
    public static function toSnake(string $name): string
    {
        if ($name === '') {
            return '';
        }

        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $name);

        return strtolower($snake ?? $name);
    }

    public static function tableFromClass(string $class): string
    {
        $short = substr($class, (int) strrpos('\\' . $class, '\\'));

        return self::toSnake($short);
    }

    public static function associationColumn(string $property): string
    {
        return self::toSnake($property) . '_id';
    }

    public static function studly(string $name): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $name)));
    }
}
