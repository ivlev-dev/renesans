<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class Runtime
{
    public const ALL = ['renesans', 'revolt', 'workerman', 'openswoole'];

    public static function isAvailable(string $runtime): bool
    {
        return match ($runtime) {
            'revolt' => class_exists('Revolt\\EventLoop'),
            'workerman' => class_exists('Workerman\\Timer') && class_exists('Workerman\\Events\\Fiber'),
            'openswoole' => extension_loaded('openswoole') && class_exists('OpenSwoole\\Event'),
            'renesans' => class_exists('Renesans\\EventLoop\\Loop'),
            'amphp' => class_exists('Amp\\Http\\Server\\SocketHttpServer') && class_exists('Amp\\Websocket\\Server\\Websocket'),
            'reactphp' => class_exists('React\\Http\\HttpServer') && class_exists('React\\Socket\\SocketServer'),
            'roadrunner' => is_executable(self::roadRunnerBinary()) && class_exists('Spiral\\RoadRunner\\Http\\PSR7Worker'),
            'frankenphp' => self::frankenPhpWorks(),
            default => false,
        };
    }

    public static function frankenPhpWorks(): bool
    {
        $binary = self::frankenPhpBinary();

        if (!is_executable($binary)) {
            return false;
        }

        $output = @shell_exec(escapeshellarg($binary) . ' version 2>&1');
        $text = is_string($output) ? trim($output) : '';

        return $text !== '' && !str_contains($text, 'GLIBC') && !str_contains($text, 'not found') && str_contains($text, 'FrankenPHP');
    }

    public static function unavailableReason(string $runtime): string
    {
        return match ($runtime) {
            'revolt' => 'revolt/event-loop is not installed',
            'workerman' => 'workerman/workerman is not installed',
            'openswoole' => 'openswoole extension is not loaded',
            'renesans' => 'renesans/event-loop (Renesans\\EventLoop\\Loop) is not available',
            'amphp' => 'amphp/http-server or amphp/websocket-server is not installed',
            'reactphp' => 'react/http or react/socket is not installed',
            'roadrunner' => 'RoadRunner binary or spiral/roadrunner-http is not available',
            'frankenphp' => is_executable(self::frankenPhpBinary())
                ? 'FrankenPHP binary is unusable in this environment (GLIBC/profile mismatch or failed version check)'
                : 'FrankenPHP binary is not available',
            default => "unknown runtime: {$runtime}",
        };
    }

    public static function roadRunnerBinary(): string
    {
        $configured = getenv('RR_BIN');

        return is_string($configured) && $configured !== '' ? $configured : '/usr/local/bin/rr';
    }

    public static function frankenPhpBinary(): string
    {
        $configured = getenv('FRANKENPHP_BIN');

        return is_string($configured) && $configured !== '' ? $configured : '/usr/local/bin/frankenphp';
    }

    /**
     * @return list<string>
     */
    public static function fromOption(?string $value): array
    {
        if ($value === null || $value === '' || $value === 'all') {
            return self::ALL;
        }

        $runtimes = array_values(array_filter(explode(',', $value), static fn (string $r): bool => $r !== ''));
        foreach ($runtimes as $runtime) {
            if (!in_array($runtime, self::ALL, true)) {
                throw new \InvalidArgumentException("Unknown runtime: {$runtime}");
            }
        }

        return $runtimes;
    }
}
