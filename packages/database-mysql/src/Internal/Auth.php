<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

use Renesans\Database\Exception\ConnectionException;

final class Auth
{
    private function __construct()
    {
    }

    public static function scramble(string $plugin, string $password, string $salt): string
    {
        return match ($plugin) {
            'caching_sha2_password' => self::cachingSha2Password($password, $salt),
            'mysql_native_password', '' => self::mysqlNativePassword($password, $salt),
            default => throw new ConnectionException('Unsupported MySQL authentication plugin: ' . $plugin),
        };
    }

    public static function mysqlNativePassword(string $password, string $salt): string
    {
        if ($password === '') {
            return '';
        }

        $stageOne = sha1($password, true);
        $stageTwo = sha1($stageOne, true);

        return $stageOne ^ sha1($salt . $stageTwo, true);
    }

    public static function cachingSha2Password(string $password, string $salt): string
    {
        if ($password === '') {
            return '';
        }

        $stageOne = hash('sha256', $password, true);
        $stageTwo = hash('sha256', $stageOne, true);

        return $stageOne ^ hash('sha256', $stageTwo . $salt, true);
    }

    public static function xorWithSalt(string $value, string $salt): string
    {
        $saltLength = strlen($salt);

        if ($saltLength === 0) {
            throw new ConnectionException('Authentication salt is empty');
        }

        $length = strlen($value);
        $result = '';

        for ($i = 0; $i < $length; $i++) {
            $result .= $value[$i] ^ $salt[$i % $saltLength];
        }

        return $result;
    }
}
