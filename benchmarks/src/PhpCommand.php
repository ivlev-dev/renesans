<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

/**
 * Единый профиль PHP для benchmark-процессов.
 *
 * Совпадает с benchmarks/docker/php.ini (Docker-образ включает opcache CLI и
 * tracing JIT 128M), чтобы локальные прогоны и CI измеряли одинаковый код.
 * Переопределение — через переменную окружения BENCH_PHP_FLAGS (пробело-
 * разделённые флаги PHP, например "-d opcache.enable_cli=1 -d opcache.jit=disable");
 * пустое значение отключает добавление флагов.
 */
final class PhpCommand
{
    /** @var list<string> */
    public const DEFAULT_FLAGS = [
        '-d',
        'memory_limit=-1',
        '-d',
        'opcache.enable_cli=1',
        '-d',
        'opcache.jit=tracing',
        '-d',
        'opcache.jit_buffer_size=128M',
    ];

    /**
     * @return list<string>
     */
    public static function flags(): array
    {
        $configured = getenv('BENCH_PHP_FLAGS');

        if (is_string($configured)) {
            $trimmed = trim($configured);
            if ($trimmed === '') {
                return [];
            }

            $parts = preg_split('/\s+/', $trimmed);

            return $parts === false ? [] : array_values(array_filter($parts, static fn (string $flag): bool => $flag !== ''));
        }

        return self::DEFAULT_FLAGS;
    }

    /**
     * @param list<string> $args
     * @return list<string>
     */
    public static function script(string $script, array $args = []): array
    {
        return array_merge([PHP_BINARY], self::flags(), [$script], $args);
    }

    /**
     * Эффективные значения INI для дочернего benchmark-процесса: флаги из
     * BENCH_PHP_FLAGS/DEFAULT_FLAGS имеют приоритет над текущим php.ini.
     */
    public static function effectiveIni(string $key): string|false
    {
        $flags = self::flags();

        for ($i = 0, $count = count($flags); $i < $count; $i++) {
            $flag = $flags[$i];

            if ($flag === '-d' && isset($flags[$i + 1]) && str_starts_with($flags[$i + 1], $key . '=')) {
                return substr($flags[$i + 1], strlen($key) + 1);
            }

            if (str_starts_with($flag, '-d' . $key . '=')) {
                return substr($flag, strlen('-d' . $key . '='));
            }
        }

        return ini_get($key);
    }

    /**
     * Описание профиля дочерних benchmark-процессов (run-packages, run-all, run-servers),
     * где основная часть измерений выполняется в отдельном PHP-процессе.
     *
     * @return array<string, mixed>
     */
    public static function environment(): array
    {
        return [
            'php' => PHP_VERSION,
            'php_flags' => self::flags(),
            'memory_limit' => self::effectiveIni('memory_limit'),
            'opcache_enable_cli' => self::effectiveIni('opcache.enable_cli'),
            'opcache_jit' => self::effectiveIni('opcache.jit'),
            'opcache_jit_buffer_size' => self::effectiveIni('opcache.jit_buffer_size'),
            'load_average' => sys_getloadavg()[0] ?? null,
        ];
    }

    /**
     * Описание профиля текущего (родительского) процесса для раннеров, которые
     * измеряют in-process клиент сами, а дочерние серверы запускают с flags().
     *
     * @return array<string, mixed>
     */
    public static function localEnvironment(): array
    {
        return [
            'php' => PHP_VERSION,
            'php_flags' => self::flags(),
            'memory_limit' => ini_get('memory_limit'),
            'opcache_enable_cli' => ini_get('opcache.enable_cli'),
            'opcache_jit' => ini_get('opcache.jit'),
            'opcache_jit_buffer_size' => ini_get('opcache.jit_buffer_size'),
            'load_average' => sys_getloadavg()[0] ?? null,
        ];
    }
}
