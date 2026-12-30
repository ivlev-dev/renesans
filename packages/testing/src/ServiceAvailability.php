<?php

declare(strict_types=1);

namespace Renesans\Testing;

use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * Единый readiness/skip-контракт для интеграционных тестов, которым нужны
 * внешние сервисы (Redis, MongoDB, Qdrant, Manticore и др.).
 *
 * Поведение:
 *  - по умолчанию недоступный сервис даёт markTestSkipped с диагностикой endpoint'а;
 *  - RENESANS_TEST_SKIP_SERVICES=1|all|<список> принудительно пропускает сервисные тесты;
 *  - RENESANS_TEST_REQUIRE_SERVICES=1|all|<список> (или allowSkip=false) запрещает skip
 *    и валит тест с понятной ошибкой (используется в CI);
 *  - проба — короткий TCP connect с таймаутом по умолчанию 0.5 с (не более 2 с).
 */
final class ServiceAvailability
{
    private const float DEFAULT_TIMEOUT = 0.5;

    private const int PROBE_CACHE_LIMIT = 64;

    /** @var array<string, bool> */
    private static array $probeCache = [];

    public static function requireRedis(TestCase $test, bool $allowSkip = true, float $timeout = self::DEFAULT_TIMEOUT): void
    {
        self::requireTcpService(
            $test,
            'redis',
            self::env('REDIS_HOST', 'redis'),
            self::envPort('REDIS_PORT', 6379),
            $allowSkip,
            $timeout,
        );
    }

    public static function requireMongo(TestCase $test, bool $allowSkip = true, float $timeout = self::DEFAULT_TIMEOUT): void
    {
        self::requireTcpService(
            $test,
            'mongodb',
            self::env('MONGO_HOST', 'mongo'),
            self::envPort('MONGO_PORT', 27017),
            $allowSkip,
            $timeout,
        );
    }

    public static function requireQdrant(TestCase $test, bool $allowSkip = true, float $timeout = self::DEFAULT_TIMEOUT): void
    {
        [$host, $port] = self::parseUrlEndpoint(
            self::env('QDRANT_URL', 'http://qdrant:6333'),
            6333,
        );

        self::requireTcpService($test, 'qdrant', $host, $port, $allowSkip, $timeout);
    }

    public static function requireManticore(TestCase $test, bool $allowSkip = true, float $timeout = self::DEFAULT_TIMEOUT): void
    {
        [$host, $port] = self::parseUrlEndpoint(
            self::env('MANTICORE_URL', 'http://manticore:9308'),
            9308,
        );

        self::requireTcpService($test, 'manticore', $host, $port, $allowSkip, $timeout);
    }

    public static function requireTcpService(
        TestCase $test,
        string $service,
        string $host,
        int $port,
        bool $allowSkip = true,
        float $timeout = self::DEFAULT_TIMEOUT,
    ): void {
        $required = !$allowSkip || self::requirementRequested($service);

        if (!$required && self::skipRequested($service)) {
            $test->markTestSkipped(self::skipMessage($service, $host, $port, 'RENESANS_TEST_SKIP_SERVICES'));
        }

        if (self::isTcpAvailable($host, $port, min(2.0, max(0.05, $timeout)))) {
            return;
        }

        $message = sprintf(
            'Сервис "%s" недоступен по адресу %s:%d (TCP probe, timeout %.2fs).',
            $service,
            $host,
            $port,
            $timeout,
        );

        if ($required) {
            $test->fail(
                $message . ' RENESANS_TEST_REQUIRE_SERVICES требует наличие сервиса; '
                . 'поднимите сервис или настройте endpoint.',
            );
        }

        $test->markTestSkipped(
            $message . ' Запустите сервис (docker compose up -d) или задайте endpoint; '
            . 'для явного пропуска сервисных тестов: RENESANS_TEST_SKIP_SERVICES=1.',
        );
    }

    public static function isTcpAvailable(string $host, int $port, float $timeout = self::DEFAULT_TIMEOUT): bool
    {
        $host = trim($host);

        if ($host === '' || $port < 1 || $port > 65535) {
            return false;
        }

        $key = $host . ':' . $port;

        if (array_key_exists($key, self::$probeCache)) {
            return self::$probeCache[$key];
        }

        $addressHost = str_contains($host, ':') && !str_starts_with($host, '[')
            ? '[' . $host . ']'
            : $host;
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $stream = @stream_socket_client(
            'tcp://' . $addressHost . ':' . $port,
            $errno,
            $errstr,
            min(2.0, max(0.05, $timeout)),
        );

        if (!is_resource($stream)) {
            if (count(self::$probeCache) >= self::PROBE_CACHE_LIMIT) {
                unset(self::$probeCache[array_key_first(self::$probeCache)]);
            }

            return self::$probeCache[$key] = false;
        }

        fclose($stream);

        if (count(self::$probeCache) >= self::PROBE_CACHE_LIMIT) {
            unset(self::$probeCache[array_key_first(self::$probeCache)]);
        }

        return self::$probeCache[$key] = true;
    }

    public static function clearProbeCache(): void
    {
        self::$probeCache = [];
    }

    public static function skipRequested(?string $service = null): bool
    {
        return self::matchesEnvList('RENESANS_TEST_SKIP_SERVICES', $service);
    }

    public static function requirementRequested(?string $service = null): bool
    {
        return self::matchesEnvList('RENESANS_TEST_REQUIRE_SERVICES', $service);
    }

    /**
     * @return array{0: string, 1: int}
     */
    public static function parseUrlEndpoint(string $url, int $defaultPort): array
    {
        $parts = parse_url(trim($url));

        if ($parts === false) {
            return ['127.0.0.1', $defaultPort];
        }

        $host = isset($parts['host']) && $parts['host'] !== ''
            ? $parts['host']
            : '127.0.0.1';
        $scheme = isset($parts['scheme'])
            ? strtolower($parts['scheme'])
            : '';

        if (isset($parts['port']) && $parts['port'] > 0) {
            $port = $parts['port'];
        } elseif ($scheme === 'https') {
            $port = 443;
        } elseif ($scheme === 'http') {
            $port = 80;
        } else {
            $port = $defaultPort;
        }

        return [$host, $port];
    }

    private static function matchesEnvList(string $envName, ?string $service): bool
    {
        $raw = getenv($envName);

        if ($raw === false) {
            return false;
        }

        $raw = trim($raw);

        if ($raw === '' || $raw === '0' || strtolower($raw) === 'false' || strtolower($raw) === 'no') {
            return false;
        }

        if ($raw === '1' || strtolower($raw) === 'true' || strtolower($raw) === 'all' || $raw === '*') {
            return true;
        }

        if ($service === null) {
            return false;
        }

        $wanted = [strtolower($service)];

        if (strtolower($service) === 'mongodb') {
            $wanted[] = 'mongo';
        } elseif (strtolower($service) === 'mongo') {
            $wanted[] = 'mongodb';
        }

        foreach (explode(',', $raw) as $item) {
            $item = strtolower(trim($item));

            if ($item !== '' && in_array($item, $wanted, true)) {
                return true;
            }
        }

        return false;
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private static function envPort(string $name, int $default): int
    {
        $value = getenv($name);

        if (!is_string($value) || trim($value) === '') {
            return $default;
        }

        $port = (int) trim($value);

        return $port > 0 && $port <= 65535 ? $port : $default;
    }

    private static function skipMessage(string $service, string $host, int $port, string $env): string
    {
        return sprintf(
            'Сервисные тесты для "%s" (%s:%d) пропущены принудительно через %s.',
            $service,
            $host,
            $port,
            $env,
        );
    }
}
