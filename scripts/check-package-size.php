#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Guard размера пакетов монорепозитория: число PHP-файлов, LOC и объявленных типов в packages/<pkg>/src.
 *
 * Для пакетов, уже превышающих дефолтные лимиты, действуют явные baseline-лимиты с запасом
 * на рост. Превышение любого лимита завершает проверку с кодом 1.
 *
 * Использование:
 *   php scripts/check-package-size.php
 *   php scripts/check-package-size.php --top=15
 *   php scripts/check-package-size.php --self-test
 *   php scripts/check-package-size.php --help
 */

const DEFAULT_MAX_FILES = 45;
const DEFAULT_MAX_LOC = 6500;
const DEFAULT_MAX_TYPES = 45;
const DEFAULT_TOP = 10;

/**
 * Явные лимиты для существующих крупных пакетов (обоснование — docs/architecture/package-decomposition.md).
 *
 * @var array<string, array{files:int, loc:int, types:int}>
 */
const PACKAGE_SIZE_BASELINE = [
    'quic' => ['files' => 220, 'loc' => 46000, 'types' => 220],
    'application-bindings' => ['files' => 105, 'loc' => 18000, 'types' => 100],
    'http-core' => ['files' => 105, 'loc' => 15500, 'types' => 105],
    'oauth2-server' => ['files' => 120, 'loc' => 13000, 'types' => 120],
    'orm' => ['files' => 80, 'loc' => 17000, 'types' => 80],
    'observability' => ['files' => 85, 'loc' => 10500, 'types' => 85],
    'webdav' => ['files' => 75, 'loc' => 8500, 'types' => 75],
    'oidc' => ['files' => 68, 'loc' => 8000, 'types' => 68],
    'auth' => ['files' => 65, 'loc' => 8000, 'types' => 65],
    'mailer' => ['files' => 60, 'loc' => 6000, 'types' => 60],
    'openapi' => ['files' => 60, 'loc' => 11000, 'types' => 60],
    'validation' => ['files' => 60, 'loc' => 5000, 'types' => 60],
    'http-client' => ['files' => 52, 'loc' => 12000, 'types' => 52],
    'http-server' => ['files' => 50, 'loc' => 10500, 'types' => 50],
];

final class PackageSizeCheckException extends RuntimeException
{
}

/**
 * @return array{help:bool, self_test:bool, top:int}
 */
function parsePackageSizeOptions(array $argv): array
{
    $options = [
        'help' => false,
        'self_test' => false,
        'top' => DEFAULT_TOP,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if (!is_string($argument)) {
            throw new PackageSizeCheckException('Аргументы должны быть строками');
        }

        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
            continue;
        }

        if ($argument === '--self-test') {
            $options['self_test'] = true;
            continue;
        }

        if (str_starts_with($argument, '--top=')) {
            $value = substr($argument, 6);

            if (!ctype_digit($value) || (int) $value < 1 || (int) $value > 100) {
                throw new PackageSizeCheckException('--top должен быть целым числом от 1 до 100');
            }

            $options['top'] = (int) $value;
            continue;
        }

        throw new PackageSizeCheckException('Неизвестная опция: ' . $argument);
    }

    return $options;
}

function printPackageSizeHelp(): void
{
    echo <<<TXT
Использование: php scripts/check-package-size.php [опции]

Опции:
  --top=N       Показать N самых крупных пакетов по LOC (по умолчанию 10)
  --self-test   Запустить встроенный self-test на временном дереве
  --help, -h    Показать эту справку

Дефолтные лимиты: 45 PHP-файлов, 6500 LOC, 45 типов в packages/<pkg>/src.
Для крупных пакетов действуют явные baseline-лимиты из PACKAGE_SIZE_BASELINE.
Код выхода: 0 — лимиты соблюдены, 1 — превышение или ошибка.
TXT;
}

/**
 * @return array{files:int, loc:int, types:int}
 */
function analyzePackageSource(string $sourceDirectory): array
{
    if (!is_dir($sourceDirectory)) {
        throw new PackageSizeCheckException('Каталог исходников не найден: ' . $sourceDirectory);
    }

    $files = 0;
    $loc = 0;
    $types = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourceDirectory, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $contents = file_get_contents($file->getPathname());

        if ($contents === false) {
            throw new PackageSizeCheckException('Не удалось прочитать файл: ' . $file->getPathname());
        }

        $files++;
        $loc += substr_count($contents, "\n");

        if ($contents !== '' && !str_ends_with($contents, "\n")) {
            $loc++;
        }

        $matches = preg_match_all(
            '/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+[A-Za-z_]/m',
            $contents,
        );

        if ($matches !== false) {
            $types += $matches;
        }
    }

    return ['files' => $files, 'loc' => $loc, 'types' => $types];
}

/**
 * @return array<string, array{files:int, loc:int, types:int}>
 */
function collectPackageMetrics(string $root): array
{
    $packagesDirectory = $root . '/packages';

    if (!is_dir($packagesDirectory)) {
        throw new PackageSizeCheckException('Каталог packages не найден: ' . $packagesDirectory);
    }

    $metrics = [];
    $directories = glob($packagesDirectory . '/*/src', GLOB_ONLYDIR);

    if ($directories === false) {
        $directories = [];
    }

    foreach ($directories as $sourceDirectory) {
        $package = basename(dirname($sourceDirectory));
        $metrics[$package] = analyzePackageSource($sourceDirectory);
    }

    ksort($metrics);

    return $metrics;
}

/**
 * @param array{files:int, loc:int, types:int} $metrics
 * @param array<string, array{files:int, loc:int, types:int}> $baseline
 * @return array{files:int, loc:int, types:int, source:string}
 */
function limitsForPackage(string $package, array $baseline): array
{
    if (isset($baseline[$package])) {
        return $baseline[$package] + ['source' => 'baseline'];
    }

    return [
        'files' => DEFAULT_MAX_FILES,
        'loc' => DEFAULT_MAX_LOC,
        'types' => DEFAULT_MAX_TYPES,
        'source' => 'default',
    ];
}

/**
 * @param array<string, array{files:int, loc:int, types:int}> $metrics
 * @param array<string, array{files:int, loc:int, types:int}> $baseline
 * @return list<string>
 */
function findPackageSizeViolations(array $metrics, array $baseline): array
{
    $violations = [];

    foreach ($metrics as $package => $stats) {
        $limits = limitsForPackage($package, $baseline);

        foreach (['files' => 'PHP-файлов', 'loc' => 'LOC', 'types' => 'типов'] as $dimension => $label) {
            if ($stats[$dimension] > $limits[$dimension]) {
                $violations[] = sprintf(
                    'пакет %s: %s %d > лимита %d (%s)',
                    $package,
                    $label,
                    $stats[$dimension],
                    $limits[$dimension],
                    $limits['source'],
                );
            }
        }
    }

    return $violations;
}

/**
 * @param array<string, array{files:int, loc:int, types:int}> $metrics
 * @param array<string, array{files:int, loc:int, types:int}> $baseline
 */
function printTopPackages(array $metrics, array $baseline, int $top): void
{
    $rows = [];

    foreach ($metrics as $package => $stats) {
        $rows[] = ['package' => $package, 'stats' => $stats, 'limits' => limitsForPackage($package, $baseline)];
    }

    usort($rows, static function (array $left, array $right): int {
        /** @var array{package:string, stats:array{files:int, loc:int, types:int}, limits:array{files:int, loc:int, types:int, source:string}} $left */
        /** @var array{package:string, stats:array{files:int, loc:int, types:int}, limits:array{files:int, loc:int, types:int, source:string}} $right */
        return [$right['stats']['loc'], $right['stats']['files'], $left['package']]
            <=> [$left['stats']['loc'], $left['stats']['files'], $right['package']];
    });

    echo sprintf("Топ-%d пакетов по LOC:\n", min($top, count($rows)));
    echo sprintf(
        "  %-24s %7s %8s %6s  %-25s %s\n",
        'Пакет',
        'Файлов',
        'LOC',
        'Типов',
        'Лимит ф/LOC/т',
        'Источник',
    );

    foreach (array_slice($rows, 0, $top) as $row) {
        $limits = $row['limits'];
        echo sprintf(
            "  %-24s %7d %8d %6d  %6d/%-7d/%-6d %s\n",
            $row['package'],
            $row['stats']['files'],
            $row['stats']['loc'],
            $row['stats']['types'],
            $limits['files'],
            $limits['loc'],
            $limits['types'],
            $limits['source'],
        );
    }
}

/**
 * @param array<string, array{files:int, loc:int, types:int}> $baseline
 * @return int
 */
function runPackageSizeCheck(string $root, array $baseline, int $top): int
{
    $metrics = collectPackageMetrics($root);
    $totalFiles = 0;
    $totalLoc = 0;
    $totalTypes = 0;

    foreach ($metrics as $stats) {
        $totalFiles += $stats['files'];
        $totalLoc += $stats['loc'];
        $totalTypes += $stats['types'];
    }

    echo sprintf(
        "Пакетов с src: %d; файлов: %d; LOC: %d; типов: %d\n",
        count($metrics),
        $totalFiles,
        $totalLoc,
        $totalTypes,
    );
    printTopPackages($metrics, $baseline, $top);

    foreach (array_keys($baseline) as $package) {
        if (!isset($metrics[$package])) {
            echo sprintf("Предупреждение: baseline-лимит для отсутствующего пакета %s\n", $package);
        }
    }

    $violations = findPackageSizeViolations($metrics, $baseline);

    foreach (array_keys($metrics) as $package) {
        $limits = limitsForPackage($package, $baseline);
        $overBaseline = $limits['source'] === 'baseline'
            && (
                $metrics[$package]['files'] > $limits['files'] * 0.9
                || $metrics[$package]['loc'] > $limits['loc'] * 0.9
                || $metrics[$package]['types'] > $limits['types'] * 0.9
            );

        if ($overBaseline) {
            echo sprintf(
                "Внимание: пакет %s использует более 90%% baseline-лимита — начало декомпозиции по docs/architecture/package-decomposition.md\n",
                $package,
            );
        }
    }

    if ($violations !== []) {
        foreach ($violations as $violation) {
            fwrite(STDERR, 'FAIL: ' . $violation . PHP_EOL);
        }

        return 1;
    }

    echo "Package size OK\n";

    return 0;
}

function removeSelfTestDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo) {
            continue;
        }

        if ($file->isDir()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }

    rmdir($directory);
}

function writeSelfTestFile(string $path, string $contents): void
{
    $directory = dirname($path);

    if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
        throw new PackageSizeCheckException('Не удалось создать каталог self-test: ' . $directory);
    }

    if (file_put_contents($path, $contents) === false) {
        throw new PackageSizeCheckException('Не удалось записать файл self-test: ' . $path);
    }
}

/**
 * @return int
 */
function runPackageSizeSelfTest(): int
{
    $root = sys_get_temp_dir() . '/renesans-package-size-selftest-' . bin2hex(random_bytes(4));
    $checks = 0;

    try {
        writeSelfTestFile(
            $root . '/packages/ok/src/Ok.php',
            "<?php\n\ndeclare(strict_types=1);\n\nfinal class Ok\n{\n}\n",
        );
        writeSelfTestFile(
            $root . '/packages/big/src/One.php',
            "<?php\n\nfinal class One\n{\n}\n",
        );
        writeSelfTestFile(
            $root . '/packages/big/src/Two.php',
            "<?php\n\ninterface Two\n{\n}\n",
        );
        writeSelfTestFile(
            $root . '/packages/big/src/three.php',
            "<?php\n\nenum Three\n{\n    case A;\n}\n",
        );

        $metrics = collectPackageMetrics($root);
        $checks++;

        if (!isset($metrics['ok'], $metrics['big'])) {
            throw new PackageSizeCheckException('Self-test: пакеты не найдены');
        }

        if ($metrics['ok']['files'] !== 1 || $metrics['ok']['types'] !== 1) {
            throw new PackageSizeCheckException('Self-test: неверные метрики ok');
        }

        $checks++;

        if ($metrics['big']['files'] !== 3 || $metrics['big']['types'] !== 3) {
            throw new PackageSizeCheckException('Self-test: неверные метрики big');
        }

        $checks++;

        if ($metrics['big']['loc'] !== 16) {
            throw new PackageSizeCheckException('Self-test: неверный LOC big: ' . $metrics['big']['loc']);
        }

        $defaultViolations = findPackageSizeViolations($metrics, []);
        $checks++;

        if ($defaultViolations !== []) {
            throw new PackageSizeCheckException('Self-test: дефолтные лимиты не должны нарушаться на малом дереве');
        }

        $tightBaseline = ['big' => ['files' => 2, 'loc' => 14, 'types' => 2]];
        $tightViolations = findPackageSizeViolations($metrics, $tightBaseline);
        $checks++;

        if (count($tightViolations) !== 3) {
            throw new PackageSizeCheckException('Self-test: ожидались 3 нарушения по тугому baseline');
        }

        $looseBaseline = ['big' => ['files' => 10, 'loc' => 100, 'types' => 10]];
        $looseViolations = findPackageSizeViolations($metrics, $looseBaseline);
        $checks++;

        if ($looseViolations !== []) {
            throw new PackageSizeCheckException('Self-test: baseline с запасом не должен нарушаться');
        }

        $checks++;

        if (limitsForPackage('big', $looseBaseline)['source'] !== 'baseline') {
            throw new PackageSizeCheckException('Self-test: источник лимита должен быть baseline');
        }

        $checks++;

        if (limitsForPackage('ok', $looseBaseline)['source'] !== 'default') {
            throw new PackageSizeCheckException('Self-test: источник лимита должен быть default');
        }
    } finally {
        removeSelfTestDirectory($root);
    }

    echo sprintf("Self-test OK: %d проверок\n", $checks);

    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $argv = $_SERVER['argv'] ?? [];
        $options = parsePackageSizeOptions(is_array($argv) ? $argv : []);

        if ($options['help']) {
            printPackageSizeHelp();
            exit(0);
        }

        if ($options['self_test']) {
            exit(runPackageSizeSelfTest());
        }

        exit(runPackageSizeCheck(dirname(__DIR__), PACKAGE_SIZE_BASELINE, $options['top']));
    } catch (PackageSizeCheckException $exception) {
        fwrite(STDERR, 'Ошибка: ' . $exception->getMessage() . PHP_EOL);
        exit(1);
    }
}
