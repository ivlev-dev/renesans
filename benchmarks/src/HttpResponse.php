<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class HttpResponse
{
    public const RAW = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: keep-alive\r\n\r\nOK";

    /**
     * @param list<string> $argv
     */
    public static function port(array $argv): int
    {
        foreach (array_slice($argv, 1) as $arg) {
            if (str_starts_with($arg, '--port=')) {
                return self::normalizePort(substr($arg, 7));
            }
            if (ctype_digit($arg)) {
                return self::normalizePort($arg);
            }
        }

        return 9001;
    }

    private static function normalizePort(string $value): int
    {
        $port = (int) $value;

        return $port >= 1 && $port <= 65535 ? $port : 9001;
    }
}
