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
 *    (по умолчанию 70%);
 *  - опционально минимальное покрытие строк каждого файла (--min-file-line)
 *    и каждого класса (--min-class-line);
 *  - опционально минимальное покрытие ветвлений (--min-branch).
 *
 * Полный список опций — --help.
 */

const DEFAULT_MIN_TOTAL = 80.0;
const DEFAULT_MIN_CRITICAL = 70.0;
const DEFAULT_MIN_BRANCH = 40.0;
const DEFAULT_MIN_FILE_LINE = 0.0;
const DEFAULT_MIN_CLASS_LINE = 0.0;
const MIN_STATEMENTS_FOR_FLOOR = 5;
const FLOOR_EXCLUDED_FILE_PATTERNS = [
    '#(?:^|/)packages/[^/]+/src/aliases\.php$#',
    '#(?:^|/)packages/database-sqlite/src/Worker/sqlite_worker\.php$#',
    '#(?:^|/)packages/runtime/src/Runtime\.php$#',
    '#(?:^|/)packages/runtime/src/WorkerProcess\.php$#',
    '#(?:^|/)packages/application/src/Runtime/[^/]+Worker\.php$#',
];
const CRITICAL_PACKAGES = [
    'http-core',
    'http-server',
    'http2',
    'quic',
    'jwt',
    'auth',
    'security',
    'oauth2-server',
    'oidc',
    'webauthn',
    'two-factor',
    'redis',
    'database',
    'database-mysql',
    'database-postgres',
    'database-sqlite',
    'websocket',
    'webhooks',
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
 * @return array{coverage:string, min_total:float, min_critical:float, min_branch:float, min_file_line:float, min_class_line:float, help:bool}
 */
function parseCoverageOptions(array $argv): array
{
    $options = [
        'coverage' => getcwd() . '/coverage.xml',
        'min_total' => DEFAULT_MIN_TOTAL,
        'min_critical' => DEFAULT_MIN_CRITICAL,
        'min_branch' => DEFAULT_MIN_BRANCH,
        'min_file_line' => DEFAULT_MIN_FILE_LINE,
        'min_class_line' => DEFAULT_MIN_CLASS_LINE,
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

        if (str_starts_with($argument, '--min-branch=')) {
            $options['min_branch'] = parsePercent(substr($argument, 13), '--min-branch');
            continue;
        }

        if (str_starts_with($argument, '--min-file-line=')) {
            $options['min_file_line'] = parsePercent(substr($argument, 16), '--min-file-line');
            continue;
        }

        if (str_starts_with($argument, '--min-class-line=')) {
            $options['min_class_line'] = parsePercent(substr($argument, 17), '--min-class-line');
            continue;
        }

        throw new CoverageCheckException('Неизвестная опция: ' . $argument);
    }

    return $options;
}

function isExcludedFromFloor(string $fileName): bool
{
    $normalized = str_replace('\\', '/', $fileName);

    foreach (FLOOR_EXCLUDED_FILE_PATTERNS as $pattern) {
        if (preg_match($pattern, $normalized) === 1) {
            return true;
        }
    }

    return false;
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
    $minBranch = rtrim(rtrim(sprintf('%.2F', DEFAULT_MIN_BRANCH), '0'), '.');
    $minFileLine = rtrim(rtrim(sprintf('%.2F', DEFAULT_MIN_FILE_LINE), '0'), '.');
    $minClassLine = rtrim(rtrim(sprintf('%.2F', DEFAULT_MIN_CLASS_LINE), '0'), '.');
    $minStatements = MIN_STATEMENTS_FOR_FLOOR;
    $criticalPackages = implode(', ', CRITICAL_PACKAGES);

    echo <<<TXT
Использование: php scripts/check-coverage.php [опции]

Опции:
  --coverage=FILE          Clover XML отчёт (по умолчанию ./coverage.xml)
  --min-total=PERCENT      Минимальное общее покрытие строк (по умолчанию {$minTotal})
  --min-critical=PERCENT   Минимальное покрытие каждого критичного пакета (по умолчанию {$minCritical})
  --min-branch=PERCENT     Минимальное покрытие ветвлений при наличии conditionals (по умолчанию {$minBranch})
  --min-file-line=PERCENT  Минимальное покрытие строк каждого файла (по умолчанию {$minFileLine}, 0 — выключено)
  --min-class-line=PERCENT Минимальное покрытие строк каждого класса (по умолчанию {$minClassLine}, 0 — выключено)
  --help, -h               Показать эту справку

Пороги --min-file-line и --min-class-line учитывают только файлы/классы с не менее чем {$minStatements} stmt-строками.
Из них исключены bootstrap-алиасы (packages/*/src/aliases.php) и subprocess-only entrypoint'ы
(Runtime.php, WorkerProcess.php, application/src/Runtime/*Worker.php, sqlite_worker.php).
Критичные пакеты: {$criticalPackages}.
Код выхода: 0 — пороги выполнены, 1 — нарушение/ошибка чтения отчёта.
TXT;
}

/**
 * @return array{
 *     total: array{covered:int,total:int},
 *     packages: array<string, array{covered:int,total:int}>,
 *     branches: array{covered:int,total:int},
 *     files: array<string, array{covered:int,total:int}>,
 *     classes: array<string, array{covered:int,total:int,file:string}>
 * }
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
    $branchCovered = 0;
    $branchTotal = 0;
    $packages = [];
    $fileStats = [];
    $classStats = [];

    foreach ($files as $file) {
        $name = (string) ($file['name'] ?? '');
        $relativeName = str_replace('\\', '/', $name);
        $package = null;

        if (preg_match('#(?:^|/)packages/([^/]+)/src/#', $relativeName, $matches) === 1) {
            $package = $matches[1];
        }

        $fileCovered = 0;
        $fileTotal = 0;
        $lines = $file->line;

        foreach ($lines as $line) {
            $type = (string) ($line['type'] ?? 'stmt');

            if ($type !== 'stmt') {
                continue;
            }

            $fileTotal++;

            if ((int) ($line['count'] ?? 0) > 0) {
                $fileCovered++;
            }
        }

        $total += $fileTotal;
        $covered += $fileCovered;
        $fileStats[$relativeName] = ['covered' => $fileCovered, 'total' => $fileTotal];

        if ($package !== null) {
            $packages[$package] ??= ['covered' => 0, 'total' => 0];
            $packages[$package]['total'] += $fileTotal;
            $packages[$package]['covered'] += $fileCovered;
        }

        foreach ($file->class as $class) {
            $className = (string) ($class['name'] ?? '');

            if ($className === '') {
                continue;
            }

            $classMetrics = $class->metrics ?? null;

            if ($classMetrics === null) {
                continue;
            }

            $classTotal = max(0, (int) ($classMetrics['statements'] ?? 0));
            $classCovered = max(0, min($classTotal, (int) ($classMetrics['coveredstatements'] ?? 0)));
            $classStats[$className] = [
                'covered' => $classCovered,
                'total' => $classTotal,
                'file' => $relativeName,
            ];
        }

        $metrics = $file->metrics ?? null;
        $conditionals = $metrics !== null ? (int) ($metrics['conditionals'] ?? 0) : 0;
        $coveredConditionals = $metrics !== null ? (int) ($metrics['coveredconditionals'] ?? 0) : 0;
        $branchTotal += max(0, $conditionals);
        $branchCovered += max(0, min($conditionals, $coveredConditionals));
    }

    return [
        'total' => ['covered' => $covered, 'total' => $total],
        'packages' => $packages,
        'branches' => ['covered' => $branchCovered, 'total' => $branchTotal],
        'files' => $fileStats,
        'classes' => $classStats,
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

    if ($coverage['branches']['total'] > 0) {
        $branchPercent = percent($coverage['branches']);
        printf(
            "Общее покрытие ветвлений: %.2f%% (%d/%d), порог %.2f%%\n",
            $branchPercent,
            $coverage['branches']['covered'],
            $coverage['branches']['total'],
            $options['min_branch'],
        );

        if ($branchPercent + 1e-9 < $options['min_branch']) {
            $failures[] = sprintf('покрытие ветвлений %.2f%% ниже порога %.2f%%', $branchPercent, $options['min_branch']);
        }
    } else {
        printf(
            "Покрытие ветвлений: данные conditionals отсутствуют (PCOV не измеряет ветви), порог %.2f%% пропущен\n",
            $options['min_branch'],
        );
    }

    if ($options['min_file_line'] > 0.0) {
        $belowFloor = [];

        foreach ($coverage['files'] as $fileName => $fileStats) {
            if ($fileStats['total'] < MIN_STATEMENTS_FOR_FLOOR || isExcludedFromFloor($fileName)) {
                continue;
            }

            $filePercent = percent($fileStats);

            if ($filePercent + 1e-9 < $options['min_file_line']) {
                $belowFloor[] = sprintf('%s: %.2f%% (%d/%d)', $fileName, $filePercent, $fileStats['covered'], $fileStats['total']);
            }
        }

        printf(
            "Покрытие строк файлов ниже %.2f%%: %d файлов\n",
            $options['min_file_line'],
            count($belowFloor),
        );

        if ($belowFloor !== []) {
            foreach (array_slice($belowFloor, 0, 10) as $entry) {
                fwrite(STDERR, '  - ' . $entry . PHP_EOL);
            }

            $failures[] = sprintf('%d файлов ниже порога покрытия строк %.2f%%', count($belowFloor), $options['min_file_line']);
        }
    }

    if ($options['min_class_line'] > 0.0) {
        $belowFloor = [];

        foreach ($coverage['classes'] as $className => $classStats) {
            if ($classStats['total'] < MIN_STATEMENTS_FOR_FLOOR || isExcludedFromFloor($classStats['file'])) {
                continue;
            }

            $classPercent = percent($classStats);

            if ($classPercent + 1e-9 < $options['min_class_line']) {
                $belowFloor[] = sprintf(
                    '%s (%s): %.2f%% (%d/%d)',
                    $className,
                    $classStats['file'],
                    $classPercent,
                    $classStats['covered'],
                    $classStats['total'],
                );
            }
        }

        printf(
            "Покрытие строк классов ниже %.2f%%: %d классов\n",
            $options['min_class_line'],
            count($belowFloor),
        );

        if ($belowFloor !== []) {
            foreach (array_slice($belowFloor, 0, 10) as $entry) {
                fwrite(STDERR, '  - ' . $entry . PHP_EOL);
            }

            $failures[] = sprintf('%d классов ниже порога покрытия строк %.2f%%', count($belowFloor), $options['min_class_line']);
        }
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
