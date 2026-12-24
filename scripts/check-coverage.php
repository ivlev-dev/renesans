#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Coverage-гейт для CI по Clover-отчёту PHPUnit/PCOV.
 *
 * Проверяет:
 *  - наличие непустых данных покрытия (stmt lines);
 *  - общий процент покрытых строк не ниже --min-total (по умолчанию 80%);
 *  - процент покрытых строк в критичных пакетах не ниже --min-critical
 *    (по умолчанию 70%).
 *
 * Полный список опций — --help.
 */

const DEFAULT_MIN_TOTAL = 80.0;
const DEFAULT_MIN_CRITICAL = 70.0;
const CRITICAL_PACKAGES = [
    'http-core',
    'http-server',
    'http2',
    'quic',
    'jwt',
    'auth',
    'security',
    'application-bindings',
    'auth-audit',
    'auth-storage',
    'auth-storage-auth',
    'auth-storage-oauth2-client',
    'auth-storage-oauth2-server',
    'auth-storage-oidc',
    'auth-storage-rate-limit',
    'auth-storage-two-factor',
    'auth-storage-webauthn',
    'testing-phpunit',
];

final class CoverageCheckException extends RuntimeException
{
}

/**
 * @param array<int, mixed> $argv
 * @return array{coverage:string, min_total:float, min_critical:float, help:bool}
 */
function parseCoverageOptions(array $argv): array
{
    $options = [
        'coverage' => getcwd() . '/coverage.xml',
        'min_total' => DEFAULT_MIN_TOTAL,
        'min_critical' => DEFAULT_MIN_CRITICAL,
        'help' => false,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if (!is_string($argument)) {
            throw new CoverageCheckException('Аргументы должны быть строками');
        }

        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
            continue;
        }

        if (str_starts_with($argument, '--coverage=')) {
            $value = substr($argument, 11);
            if ($value === '') {
                throw new CoverageCheckException('Пустое значение --coverage');
            }
            $options['coverage'] = $value;
            continue;
        }

        if (str_starts_with($argument, '--min-total=')) {
            $options['min_total'] = parsePercent(substr($argument, 12), '--min-total');
            continue;
        }

        if (str_starts_with($argument, '--min-critical=')) {
            $options['min_critical'] = parsePercent(substr($argument, 15), '--min-critical');
            continue;
        }

        throw new CoverageCheckException('Неизвестная опция: ' . $argument);
    }

    return $options;
}

function parsePercent(string $value, string $option): float
{
    if (!is_numeric($value)) {
        throw new CoverageCheckException($option . ' должен быть числом');
    }

    $percent = (float) $value;

    if (!is_finite($percent) || $percent < 0.0 || $percent > 100.0) {
        throw new CoverageCheckException($option . ' должен быть в диапазоне 0..100');
    }

    return $percent;
}

function printCoverageHelp(): void
{
    $minTotal = rtrim(rtrim(sprintf('%.2F', DEFAULT_MIN_TOTAL), '0'), '.');
    $minCritical = rtrim(rtrim(sprintf('%.2F', DEFAULT_MIN_CRITICAL), '0'), '.');
    $criticalPackages = implode(', ', CRITICAL_PACKAGES);

    echo <<<TXT
Использование: php scripts/check-coverage.php [опции]

Опции:
  --coverage=FILE        Clover XML отчёт (по умолчанию ./coverage.xml)
  --min-total=PERCENT    Минимальное общее покрытие строк (по умолчанию {$minTotal})
  --min-critical=PERCENT Минимальное покрытие каждого критичного пакета (по умолчанию {$minCritical})
  --help, -h             Показать эту справку

Критичные пакеты: {$criticalPackages}.
Код выхода: 0 — пороги выполнены, 1 — нарушение/ошибка чтения отчёта.
TXT;
}

/**
 * @return array{total: array{covered:int,total:int}, packages: array<string, array{covered:int,total:int}>}
 */
function parseClover(string $path): array
{
    if (!is_file($path)) {
        throw new CoverageCheckException('Файл покрытия не найден: ' . $path);
    }

    $contents = file_get_contents($path);

    if ($contents === false) {
        throw new CoverageCheckException('Не удалось прочитать файл покрытия: ' . $path);
    }

    $previous = libxml_use_internal_errors(true);

    try {
        $xml = simplexml_load_string($contents);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }

    if ($xml === false) {
        throw new CoverageCheckException('Некорректный XML в файле покрытия: ' . $path);
    }

    $files = $xml->xpath('//file');

    if (!is_array($files)) {
        $files = [];
    }

    $covered = 0;
    $total = 0;
    $packages = [];

    foreach ($files as $file) {
        $name = (string) ($file['name'] ?? '');
        $package = null;

        if (preg_match('#(?:^|/)packages/([^/]+)/src/#', str_replace('\\', '/', $name), $matches) === 1) {
            $package = $matches[1];
        }

        $lines = $file->line;

        foreach ($lines as $line) {
            $type = (string) ($line['type'] ?? 'stmt');

            if ($type !== 'stmt') {
                continue;
            }

            $total++;

            if ((int) ($line['count'] ?? 0) > 0) {
                $covered++;
            }

            if ($package !== null) {
                $packages[$package] ??= ['covered' => 0, 'total' => 0];
                $packages[$package]['total']++;

                if ((int) ($line['count'] ?? 0) > 0) {
                    $packages[$package]['covered']++;
                }
            }
        }
    }

    return [
        'total' => ['covered' => $covered, 'total' => $total],
        'packages' => $packages,
    ];
}

/**
 * @param array{covered:int,total:int} $stats
 */
function percent(array $stats): float
{
    if ($stats['total'] === 0) {
        return 0.0;
    }

    return $stats['covered'] / $stats['total'] * 100.0;
}

/**
 * @param array<int, mixed> $argv
 */
function runCoverageCheck(array $argv): int
{
    try {
        $options = parseCoverageOptions($argv);
    } catch (CoverageCheckException $exception) {
        fwrite(STDERR, 'Ошибка опций: ' . $exception->getMessage() . PHP_EOL);

        return 1;
    }

    if ($options['help']) {
        printCoverageHelp();

        return 0;
    }

    try {
        $coverage = parseClover($options['coverage']);
    } catch (CoverageCheckException $exception) {
        fwrite(STDERR, 'Ошибка покрытия: ' . $exception->getMessage() . PHP_EOL);

        return 1;
    }

    if ($coverage['total']['total'] === 0) {
        fwrite(STDERR, "В отчёте покрытия нет stmt-строк (пустой отчёт или PCOV не включён)\n");

        return 1;
    }

    $failures = [];
    $totalPercent = percent($coverage['total']);

    printf(
        "Общее покрытие строк: %.2f%% (%d/%d), порог %.2f%%\n",
        $totalPercent,
        $coverage['total']['covered'],
        $coverage['total']['total'],
        $options['min_total'],
    );

    if ($totalPercent + 1e-9 < $options['min_total']) {
        $failures[] = sprintf('общее покрытие %.2f%% ниже порога %.2f%%', $totalPercent, $options['min_total']);
    }

    foreach (CRITICAL_PACKAGES as $package) {
        if (!isset($coverage['packages'][$package]) || $coverage['packages'][$package]['total'] === 0) {
            printf("Критичный пакет %-32s: нет данных покрытия\n", $package);
            $failures[] = sprintf('пакет %s отсутствует в отчёте покрытия', $package);
            continue;
        }

        $stats = $coverage['packages'][$package];
        $packagePercent = percent($stats);
        printf(
            "Критичный пакет %-32s: %.2f%% (%d/%d), порог %.2f%%\n",
            $package,
            $packagePercent,
            $stats['covered'],
            $stats['total'],
            $options['min_critical'],
        );

        if ($packagePercent + 1e-9 < $options['min_critical']) {
            $failures[] = sprintf(
                'покрытие пакета %s (%.2f%%) ниже порога %.2f%%',
                $package,
                $packagePercent,
                $options['min_critical'],
            );
        }
    }

    if ($failures !== []) {
        foreach ($failures as $failure) {
            fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
        }

        return 1;
    }

    echo "Coverage OK\n";

    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(runCoverageCheck($_SERVER['argv'] ?? []));
}
