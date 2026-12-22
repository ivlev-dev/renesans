#!/usr/bin/env php
<?php

declare(strict_types=1);

final class ThresholdConfigException extends RuntimeException
{
}

final class ThresholdChecker
{
    private const DEFAULT_REPORTS = [
        'packages-latest.json',
        'http2-latest.json',
        'http-features-latest.json',
        'http-client-latest.json',
        'servers-latest.json',
        'latest.json',
    ];

    private const USAGE = <<<'TEXT'
Использование: php bin/check-thresholds.php [опции]

Опции:
  --quick                Использовать quick_min_ops_per_sec (если задан)
  --file=FILE            Проверить только указанный отчёт (можно повторять или через запятую)
  --report-dir=DIR       Каталог с отчётами (по умолчанию benchmarks/results)
  --thresholds=FILE      Файл порогов (по умолчанию benchmarks/thresholds.json)
  --json                 Вывести результат в JSON
  --self-test            Прогнать встроенные проверки (partial, quick, allow_missing/skipped)
  --help, -h             Показать эту справку
TEXT;

    public function run(array $argv): int
    {
        try {
            $options = $this->parseOptions($argv);
        } catch (ThresholdConfigException $exception) {
            fwrite(STDERR, 'Ошибка опций: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        if ($options['help'] === true) {
            fwrite(STDOUT, self::USAGE . PHP_EOL);

            return 0;
        }

        if ($options['selfTest'] === true) {
            return $this->runSelfTest();
        }

        try {
            $config = $this->loadThresholds($options['thresholds']);
            if ($options['files'] !== []) {
                foreach ($options['files'] as $file) {
                    $key = $this->canonicalReportKey(basename($file));
                    if (!array_key_exists($key, $config['reports'])) {
                        throw new ThresholdConfigException('В thresholds.json нет порогов для отчёта ' . basename($file));
                    }
                }
            }
            $reportKeys = $this->resolveReportKeys($options['files'], $options['reportDir'], $config['reports']);
            $reports = [];
            foreach ($reportKeys as $key) {
                $reports[$key] = $this->loadReport($options['reportDir'], $key, $options['files']);
            }

            $checks = [];
            foreach ($reports as $key => $report) {
                foreach ($report['issues'] as $issue) {
                    $checks[] = $issue;
                }
            }

            foreach ($reports as $reportKey => $report) {
                $thresholdFile = $this->canonicalReportKey($reportKey);
                $entries = $config['reports'][$thresholdFile] ?? null;
                if ($entries === null) {
                    continue;
                }

                $only = $report['partial'] ? $report['only'] : null;

                foreach ($entries as $entry) {
                    if ($only !== null) {
                        if ($entry['group'] === null || !in_array($entry['group'], $only, true)) {
                            continue;
                        }
                    }

                    $checks[] = $this->evaluate($reportKey, $entry, $report, $options['quick']);
                }
            }
        } catch (ThresholdConfigException $exception) {
            if ($options['json'] === true) {
                fwrite(STDOUT, $this->encodeJson([
                    'status' => 'FAIL',
                    'error' => $exception->getMessage(),
                ]) . PHP_EOL);
            } else {
                fwrite(STDERR, 'Ошибка конфигурации: ' . $exception->getMessage() . PHP_EOL);
            }

            return 1;
        }

        $summary = [
            'PASS' => 0,
            'WARN' => 0,
            'MISSING' => 0,
            'FAIL' => 0,
        ];
        foreach ($checks as $check) {
            $status = $check['status'];
            if (isset($summary[$status])) {
                $summary[$status]++;
            }
        }

        $exitCode = $summary['FAIL'] > 0 ? 1 : 0;
        $result = [
            'status' => $exitCode === 0 ? 'PASS' : 'FAIL',
            'quick' => $options['quick'],
            'summary' => $summary,
            'checks' => $checks,
        ];

        if ($options['json'] === true) {
            fwrite(STDOUT, $this->encodeJson($result) . PHP_EOL);
        } else {
            $this->printTextReport($result, $reportKeys, $options);
        }

        return $exitCode;
    }

    private function parseOptions(array $argv): array
    {
        $options = [
            'quick' => false,
            'json' => false,
            'help' => false,
            'selfTest' => false,
            'files' => [],
            'reportDir' => dirname(__DIR__) . '/results',
            'thresholds' => dirname(__DIR__) . '/thresholds.json',
        ];

        foreach (array_slice($argv, 1) as $argument) {
            if (!is_string($argument)) {
                throw new ThresholdConfigException('Аргументы должны быть строками');
            }

            if ($argument === '--quick') {
                $options['quick'] = true;
                continue;
            }

            if ($argument === '--json') {
                $options['json'] = true;
                continue;
            }

            if ($argument === '--help' || $argument === '-h') {
                $options['help'] = true;
                continue;
            }

            if ($argument === '--self-test') {
                $options['selfTest'] = true;
                continue;
            }

            if (str_starts_with($argument, '--file=')) {
                $value = substr($argument, 7);
                if ($value === '') {
                    throw new ThresholdConfigException('Пустое значение --file');
                }

                foreach (explode(',', $value) as $file) {
                    $file = trim($file);
                    if ($file === '') {
                        throw new ThresholdConfigException('Пустое значение --file');
                    }
                    $options['files'][] = $file;
                }
                continue;
            }

            if (str_starts_with($argument, '--report-dir=')) {
                $value = substr($argument, 13);
                if ($value === '') {
                    throw new ThresholdConfigException('Пустое значение --report-dir');
                }
                $options['reportDir'] = rtrim($value, '/') === '' ? '/' : rtrim($value, '/');
                continue;
            }

            if (str_starts_with($argument, '--thresholds=')) {
                $value = substr($argument, 13);
                if ($value === '') {
                    throw new ThresholdConfigException('Пустое значение --thresholds');
                }
                $options['thresholds'] = $value;
                continue;
            }

            throw new ThresholdConfigException('Неизвестная опция: ' . $argument);
        }

        return $options;
    }

    private function loadThresholds(string $path): array
    {
        if (!is_file($path)) {
            throw new ThresholdConfigException('Файл порогов не найден: ' . $path);
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new ThresholdConfigException('Не удалось прочитать файл порогов: ' . $path);
        }

        try {
            $raw = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ThresholdConfigException('Некорректный JSON в ' . $path . ': ' . $exception->getMessage());
        }

        if (!is_array($raw)) {
            throw new ThresholdConfigException('Корень файла порогов должен быть объектом');
        }

        $defaultsRaw = $raw['defaults'] ?? [];
        if (!is_array($defaultsRaw)) {
            throw new ThresholdConfigException('defaults должен быть объектом');
        }
        $defaults = $this->normalizeDefaults($defaultsRaw);

        $reportsRaw = $raw['reports'] ?? null;
        if (!is_array($reportsRaw) || $reportsRaw === []) {
            throw new ThresholdConfigException('Секция reports должна быть непустым объектом');
        }

        $reports = [];
        foreach ($reportsRaw as $file => $entries) {
            if (!is_string($file) || trim($file) === '') {
                throw new ThresholdConfigException('Имя отчёта в reports должно быть непустой строкой');
            }

            if (!is_array($entries) || $entries === []) {
                throw new ThresholdConfigException('Список порогов для ' . $file . ' должен быть непустым массивом');
            }

            $normalized = [];
            foreach ($entries as $index => $entry) {
                if (!is_array($entry)) {
                    throw new ThresholdConfigException($file . '[' . (string) $index . ']: порог должен быть объектом');
                }
                $normalized[] = $this->normalizeThreshold($file, $index, $entry, $defaults);
            }

            $reports[$file] = $normalized;
        }

        return ['defaults' => $defaults, 'reports' => $reports];
    }

    private function normalizeDefaults(array $raw): array
    {
        $defaults = [
            'max_errors' => 0,
            'allow_missing' => false,
            'allow_skipped' => false,
            'warn_only' => false,
            'max_memory_peak_bytes' => null,
        ];

        foreach (['max_errors', 'allow_missing', 'allow_skipped', 'warn_only', 'max_memory_peak_bytes'] as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }

            $value = $raw[$key];
            if ($key === 'max_errors') {
                if (!is_int($value) || $value < 0) {
                    throw new ThresholdConfigException('defaults.max_errors должен быть целым >= 0');
                }
                $defaults['max_errors'] = $value;
                continue;
            }

            if ($key === 'max_memory_peak_bytes') {
                if ($value === null) {
                    $defaults['max_memory_peak_bytes'] = null;
                    continue;
                }
                if (!is_int($value) || $value < 1) {
                    throw new ThresholdConfigException('defaults.max_memory_peak_bytes должен быть целым >= 1 или null');
                }
                $defaults['max_memory_peak_bytes'] = $value;
                continue;
            }

            if (!is_bool($value)) {
                throw new ThresholdConfigException('defaults.' . $key . ' должен быть boolean');
            }
            $defaults[$key] = $value;
        }

        return $defaults;
    }

    private function normalizeThreshold(string $file, int|string $index, array $raw, array $defaults): array
    {
        $prefix = $file . '[' . (string) $index . ']';
        $benchmark = $raw['benchmark'] ?? null;
        if (!is_string($benchmark) || trim($benchmark) === '') {
            throw new ThresholdConfigException($prefix . ': benchmark должен быть непустой строкой');
        }

        $minOps = $raw['min_ops_per_sec'] ?? null;
        if (!is_int($minOps) && !is_float($minOps)) {
            throw new ThresholdConfigException($prefix . ': min_ops_per_sec должен быть числом');
        }
        if ($minOps < 0) {
            throw new ThresholdConfigException($prefix . ': min_ops_per_sec должен быть >= 0');
        }

        $quickMinOps = $raw['quick_min_ops_per_sec'] ?? null;
        if ($quickMinOps !== null) {
            if (!is_int($quickMinOps) && !is_float($quickMinOps)) {
                throw new ThresholdConfigException($prefix . ': quick_min_ops_per_sec должен быть числом');
            }
            if ($quickMinOps < 0) {
                throw new ThresholdConfigException($prefix . ': quick_min_ops_per_sec должен быть >= 0');
            }
        }

        $runtime = $raw['runtime'] ?? null;
        if ($runtime !== null && (!is_string($runtime) || $runtime === '')) {
            throw new ThresholdConfigException($prefix . ': runtime должен быть непустой строкой или null');
        }

        $group = $raw['group'] ?? null;
        if ($group !== null && (!is_string($group) || $group === '')) {
            throw new ThresholdConfigException($prefix . ': group должен быть непустой строкой или null');
        }

        $maxErrors = $raw['max_errors'] ?? $defaults['max_errors'];
        if (!is_int($maxErrors) || $maxErrors < 0) {
            throw new ThresholdConfigException($prefix . ': max_errors должен быть целым >= 0');
        }

        $maxMemory = $raw['max_memory_peak_bytes'] ?? $defaults['max_memory_peak_bytes'];
        if ($maxMemory !== null && (!is_int($maxMemory) || $maxMemory < 1)) {
            throw new ThresholdConfigException($prefix . ': max_memory_peak_bytes должен быть целым >= 1 или null');
        }

        $flags = [];
        foreach (['allow_missing', 'allow_skipped', 'warn_only'] as $key) {
            $value = $raw[$key] ?? $defaults[$key];
            if (!is_bool($value)) {
                throw new ThresholdConfigException($prefix . ': ' . $key . ' должен быть boolean');
            }
            $flags[$key] = $value;
        }

        return [
            'benchmark' => $benchmark,
            'min_ops_per_sec' => (float) $minOps,
            'quick_min_ops_per_sec' => $quickMinOps === null ? null : (float) $quickMinOps,
            'runtime' => $runtime,
            'group' => $group,
            'max_errors' => $maxErrors,
            'max_memory_peak_bytes' => $maxMemory,
            'allow_missing' => $flags['allow_missing'],
            'allow_skipped' => $flags['allow_skipped'],
            'warn_only' => $flags['warn_only'],
        ];
    }

    private function canonicalReportKey(string $key): string
    {
        if ($key !== 'packages-latest.json' && preg_match('/^packages-.+-latest\.json$/', $key) === 1) {
            return 'packages-latest.json';
        }

        return $key;
    }

    private function resolveReportKeys(array $files, string $reportDir, array $thresholdReports): array
    {
        if ($files !== []) {
            $keys = [];
            foreach ($files as $file) {
                $keys[] = basename($file);
            }

            return array_values(array_unique($keys));
        }

        $keys = [];
        foreach (self::DEFAULT_REPORTS as $default) {
            if (is_file($reportDir . '/' . $default) || array_key_exists($default, $thresholdReports)) {
                $keys[] = $default;
            }
        }

        foreach (array_keys($thresholdReports) as $thresholdFile) {
            if (!in_array($thresholdFile, $keys, true)) {
                $keys[] = $thresholdFile;
            }
        }

        return $keys;
    }

    private function loadReport(string $reportDir, string $key, array $explicitFiles): array
    {
        $path = $this->resolveReportPath($reportDir, $key, $explicitFiles);
        if ($path === null || !is_file($path)) {
            return ['records' => [], 'skipped' => [], 'issues' => [], 'partial' => false, 'only' => null];
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new ThresholdConfigException('Не удалось прочитать отчёт: ' . $path);
        }

        try {
            $raw = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ThresholdConfigException('Некорректный JSON в ' . $path . ': ' . $exception->getMessage());
        }

        if (!is_array($raw)) {
            throw new ThresholdConfigException('Отчёт ' . $path . ' должен содержать JSON-объект или массив');
        }

        $records = [];
        $rawRecords = null;
        if (isset($raw['records']) && is_array($raw['records'])) {
            $rawRecords = $raw['records'];
        } elseif (isset($raw['results']) && is_array($raw['results'])) {
            $rawRecords = $raw['results'];
        } elseif (isset($raw['benchmarks']) && is_array($raw['benchmarks'])) {
            $rawRecords = $raw['benchmarks'];
        } elseif (array_is_list($raw)) {
            $rawRecords = $raw;
        }

        if ($rawRecords !== null) {
            foreach ($rawRecords as $record) {
                if (is_array($record)) {
                    $records[] = $record;
                }
            }
        }

        $skipped = [];
        if (isset($raw['skipped']) && is_array($raw['skipped'])) {
            foreach ($raw['skipped'] as $entry) {
                if (is_array($entry)) {
                    $skipped[] = $entry;
                }
            }
        }

        $issues = [];
        if (isset($raw['failures']) && is_array($raw['failures']) && $raw['failures'] !== []) {
            $issues[] = [
                'status' => 'FAIL',
                'file' => $key,
                'benchmark' => '__report_failures__',
                'runtime' => null,
                'group' => null,
                'min_ops_per_sec' => null,
                'ops_per_sec' => null,
                'max_errors' => 0,
                'errors' => count($raw['failures']),
                'max_memory_peak_bytes' => null,
                'memory_peak_bytes' => null,
                'allowed' => false,
                'message' => 'В отчёте есть failures: ' . count($raw['failures']),
            ];
        }

        if (isset($raw['leftover_servers']) && is_array($raw['leftover_servers']) && $raw['leftover_servers'] !== []) {
            $issues[] = [
                'status' => 'FAIL',
                'file' => $key,
                'benchmark' => '__leftover_servers__',
                'runtime' => null,
                'group' => null,
                'min_ops_per_sec' => null,
                'ops_per_sec' => null,
                'max_errors' => 0,
                'errors' => count($raw['leftover_servers']),
                'max_memory_peak_bytes' => null,
                'memory_peak_bytes' => null,
                'allowed' => false,
                'message' => 'Остались серверные процессы: ' . count($raw['leftover_servers']),
            ];
        }

        $partial = ($raw['config']['partial'] ?? false) === true;
        $only = null;
        if ($partial && isset($raw['config']['only']) && is_array($raw['config']['only'])) {
            $only = array_values(array_filter($raw['config']['only'], 'is_string'));
        }

        return [
            'records' => $records,
            'skipped' => $skipped,
            'issues' => $issues,
            'partial' => $partial,
            'only' => $only,
        ];
    }

    private function resolveReportPath(string $reportDir, string $key, array $explicitFiles): ?string
    {
        foreach ($explicitFiles as $file) {
            if (basename($file) === $key) {
                if (is_file($file)) {
                    return $file;
                }

                return $reportDir . '/' . $key;
            }
        }

        return $reportDir . '/' . $key;
    }

    private function evaluate(string $file, array $threshold, array $report, bool $quick): array
    {
        $record = $this->findRecord($report['records'], $threshold);
        $skippedEntry = $record === null ? $this->findSkipped($report['skipped'], $threshold) : null;
        $isSkipped = $record !== null && (($record['skipped'] ?? false) === true);
        $reason = $this->extractReason($record ?? $skippedEntry);

        $base = [
            'file' => $file,
            'benchmark' => $threshold['benchmark'],
            'runtime' => $threshold['runtime'],
            'group' => $threshold['group'],
            'min_ops_per_sec' => $quick && $threshold['quick_min_ops_per_sec'] !== null
                ? $threshold['quick_min_ops_per_sec']
                : $threshold['min_ops_per_sec'],
            'ops_per_sec' => null,
            'max_errors' => $threshold['max_errors'],
            'errors' => null,
            'max_memory_peak_bytes' => $threshold['max_memory_peak_bytes'],
            'memory_peak_bytes' => null,
        ];

        if ($record === null && $skippedEntry === null) {
            if ($threshold['allow_missing']) {
                return $this->makeCheck('MISSING', $base, true, 'запись отсутствует (allow_missing=true)');
            }

            return $this->makeCheck('FAIL', $base, false, 'запись отсутствует в отчёте');
        }

        if ($isSkipped || $record === null) {
            $detail = 'skipped' . ($reason !== null && $reason !== '' ? ': ' . $reason : '');
            if ($threshold['allow_skipped'] || $threshold['allow_missing']) {
                return $this->makeCheck('MISSING', $base, true, $detail . ' (разрешено)');
            }

            return $this->makeCheck('FAIL', $base, false, $detail . ' (не разрешено порогом)');
        }

        $ops = $this->extractOps($record);
        $base['ops_per_sec'] = $ops;
        $errors = $this->extractNumber($record, 'errors');
        $base['errors'] = $errors;
        $memory = $this->extractNumber($record, 'memory_peak_bytes');
        $base['memory_peak_bytes'] = $memory;

        $violations = [];
        if ($ops === null) {
            $violations[] = 'отсутствует метрика ops_per_sec/requests_per_sec';
        } elseif ($ops < $base['min_ops_per_sec']) {
            $violations[] = sprintf(
                'ops/sec %.2f ниже порога %.2f',
                $ops,
                $base['min_ops_per_sec'],
            );
        }

        $errorsValue = $errors ?? 0.0;
        if ($errorsValue > $base['max_errors']) {
            $violations[] = sprintf('errors %s > %d', $this->formatNumber($errorsValue), $base['max_errors']);
        }

        if ($memory !== null && $base['max_memory_peak_bytes'] !== null && $memory > $base['max_memory_peak_bytes']) {
            $violations[] = sprintf(
                'memory_peak_bytes %s > %d',
                $this->formatNumber($memory),
                $base['max_memory_peak_bytes'],
            );
        }

        if ($violations === []) {
            return $this->makeCheck('PASS', $base, true, $this->formatPassDetail($base));
        }

        $message = implode('; ', $violations);
        if ($threshold['warn_only']) {
            return $this->makeCheck('WARN', $base, true, $message . ' (warn_only)');
        }

        return $this->makeCheck('FAIL', $base, false, $message);
    }

    private function findRecord(array $records, array $threshold): ?array
    {
        foreach ($records as $record) {
            if (($record['benchmark'] ?? null) !== $threshold['benchmark']) {
                continue;
            }

            if ($threshold['runtime'] !== null && ($record['runtime'] ?? null) !== $threshold['runtime']) {
                continue;
            }

            if ($threshold['group'] !== null && ($record['group'] ?? null) !== $threshold['group']) {
                continue;
            }

            return $record;
        }

        return null;
    }

    private function findSkipped(array $skipped, array $threshold): ?array
    {
        foreach ($skipped as $entry) {
            if (($entry['benchmark'] ?? null) !== $threshold['benchmark']) {
                continue;
            }

            if ($threshold['runtime'] !== null && ($entry['runtime'] ?? null) !== $threshold['runtime']) {
                continue;
            }

            if ($threshold['group'] !== null && ($entry['group'] ?? null) !== $threshold['group']) {
                continue;
            }

            return $entry;
        }

        return null;
    }

    private function extractOps(array $record): ?float
    {
        foreach (['ops_per_sec', 'requests_per_sec', 'messages_per_sec'] as $key) {
            $value = $this->extractNumber($record, $key);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private function extractNumber(array $record, string $key): ?float
    {
        if (!array_key_exists($key, $record)) {
            return null;
        }

        $value = $record[$key];
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }

    private function extractReason(?array $entry): ?string
    {
        if ($entry === null) {
            return null;
        }

        $reason = $entry['reason'] ?? null;

        return is_string($reason) ? $reason : null;
    }

    private function makeCheck(string $status, array $base, bool $allowed, string $message): array
    {
        return [
            'status' => $status,
            'file' => $base['file'],
            'benchmark' => $base['benchmark'],
            'runtime' => $base['runtime'],
            'group' => $base['group'],
            'min_ops_per_sec' => $base['min_ops_per_sec'],
            'ops_per_sec' => $base['ops_per_sec'],
            'max_errors' => $base['max_errors'],
            'errors' => $base['errors'],
            'max_memory_peak_bytes' => $base['max_memory_peak_bytes'],
            'memory_peak_bytes' => $base['memory_peak_bytes'],
            'allowed' => $allowed,
            'message' => $message,
        ];
    }

    private function formatPassDetail(array $base): string
    {
        $detail = sprintf(
            'ops/sec %.2f >= %.2f, errors %s <= %d',
            $base['ops_per_sec'],
            $base['min_ops_per_sec'],
            $this->formatNumber($base['errors'] ?? 0.0),
            $base['max_errors'],
        );

        if ($base['memory_peak_bytes'] !== null && $base['max_memory_peak_bytes'] !== null) {
            $detail .= sprintf(
                ', memory_peak_bytes %s <= %d',
                $this->formatNumber($base['memory_peak_bytes']),
                $base['max_memory_peak_bytes'],
            );
        }

        return $detail;
    }

    private function formatNumber(float $value): string
    {
        if (floor($value) === $value) {
            return (string) (int) $value;
        }

        return sprintf('%.2f', $value);
    }

    private function printTextReport(array $result, array $reportKeys, array $options): void
    {
        fwrite(STDOUT, 'Renesans performance thresholds' . PHP_EOL);
        fwrite(STDOUT, 'Отчёты: ' . (implode(', ', $reportKeys) ?: 'нет') . PHP_EOL);
        fwrite(STDOUT, 'Режим: ' . ($options['quick'] ? 'quick' : 'default') . PHP_EOL);
        fwrite(STDOUT, str_repeat('-', 78) . PHP_EOL);

        foreach ($result['checks'] as $check) {
            $target = $check['benchmark'];
            if ($check['runtime'] !== null) {
                $target .= ' [runtime=' . $check['runtime'] . ']';
            }
            if ($check['group'] !== null) {
                $target .= ' [group=' . $check['group'] . ']';
            }

            fwrite(
                STDOUT,
                sprintf('[%s] %s :: %s — %s', $check['status'], $check['file'], $target, $check['message']) . PHP_EOL,
            );
        }

        fwrite(STDOUT, str_repeat('-', 78) . PHP_EOL);
        $summary = $result['summary'];
        fwrite(
            STDOUT,
            sprintf(
                'Итого: PASS=%d WARN=%d MISSING=%d FAIL=%d',
                $summary['PASS'],
                $summary['WARN'],
                $summary['MISSING'],
                $summary['FAIL'],
            ) . PHP_EOL,
        );
        fwrite(STDOUT, 'Результат: ' . $result['status'] . PHP_EOL);
    }

    private function runSelfTest(): int
    {
        $directory = sys_get_temp_dir() . '/renesans-threshold-selftest-' . bin2hex(random_bytes(4));

        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            fwrite(STDERR, "self-test: cannot create temp directory\n");

            return 1;
        }

        $thresholds = [
            'version' => 1,
            'reports' => [
                'packages-latest.json' => [
                    ['benchmark' => 'bench_a', 'group' => 'g1', 'min_ops_per_sec' => 100, 'quick_min_ops_per_sec' => 50],
                    ['benchmark' => 'bench_b', 'group' => 'g2', 'min_ops_per_sec' => 10, 'allow_skipped' => true],
                    ['benchmark' => 'bench_c', 'group' => 'g1', 'min_ops_per_sec' => 20, 'allow_missing' => true],
                ],
            ],
        ];
        $thresholdsPath = $directory . '/thresholds.json';
        file_put_contents($thresholdsPath, json_encode($thresholds, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $partialPass = [
            'config' => ['quick' => true, 'only' => ['g1'], 'partial' => true, 'timeout' => 120],
            'records' => [
                ['benchmark' => 'bench_a', 'group' => 'g1', 'ops_per_sec' => 75, 'errors' => 0],
            ],
            'failures' => [],
        ];
        file_put_contents($directory . '/packages-g1-latest.json', json_encode($partialPass, JSON_THROW_ON_ERROR));

        $fullSkipped = [
            'config' => ['quick' => true, 'partial' => false],
            'records' => [
                ['benchmark' => 'bench_a', 'group' => 'g1', 'ops_per_sec' => 120, 'errors' => 0],
                ['benchmark' => 'bench_b', 'group' => 'g2', 'skipped' => true, 'reason' => 'service unavailable'],
            ],
            'failures' => [],
        ];
        file_put_contents($directory . '/packages-latest.json', json_encode($fullSkipped, JSON_THROW_ON_ERROR));

        try {
            $this->assertSelfTest(
                'partial report passes with quick threshold and only configured group',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-g1-latest.json', true),
                0,
                ['PASS' => 1, 'MISSING' => 1, 'FAIL' => 0],
            );

            $this->assertSelfTest(
                'partial report fails full threshold without --quick',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-g1-latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 1, 'FAIL' => 1],
            );

            $partialFail = $partialPass;
            $partialFail['records'][0]['ops_per_sec'] = 40;
            file_put_contents($directory . '/packages-g1-latest.json', json_encode($partialFail, JSON_THROW_ON_ERROR));
            $this->assertSelfTest(
                'partial report fails below quick threshold',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-g1-latest.json', true),
                1,
                ['PASS' => 0, 'MISSING' => 1, 'FAIL' => 1],
            );

            file_put_contents($directory . '/packages-g1-latest.json', json_encode($partialPass, JSON_THROW_ON_ERROR));

            $this->assertSelfTest(
                'full report allows skipped and missing entries',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', true),
                0,
                ['PASS' => 1, 'MISSING' => 2, 'FAIL' => 0],
            );

            $withFailures = $fullSkipped;
            $withFailures['failures'] = [['group' => 'g1', 'reason' => 'boom']];
            file_put_contents($directory . '/packages-latest.json', json_encode($withFailures, JSON_THROW_ON_ERROR));
            $this->assertSelfTest(
                'report failures produce FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', true),
                1,
                ['PASS' => 1, 'MISSING' => 2, 'FAIL' => 1],
            );

            echo "check-thresholds self-test OK (partial, quick, allow_skipped, allow_missing, failures)\n";

            return 0;
        } catch (Throwable $exception) {
            fwrite(STDERR, 'self-test failed: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
    }

    /**
     * @return array{exit:int,json:array<string, mixed>|null,stderr:string}
     */
    private function runSelfTestCommand(string $thresholdsPath, string $directory, string $file, bool $quick): array
    {
        $command = [
            PHP_BINARY,
            __FILE__,
            '--thresholds=' . $thresholdsPath,
            '--report-dir=' . $directory,
            '--file=' . $file,
            '--json',
        ];
        if ($quick) {
            $command[] = '--quick';
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('cannot start child checker process');
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        $decoded = json_decode(trim($stdout), true);

        return [
            'exit' => $exit,
            'json' => is_array($decoded) ? $decoded : null,
            'stderr' => $stderr,
        ];
    }

    /**
     * @param array{exit:int,json:array<string, mixed>|null,stderr:string} $result
     * @param array<string, int> $summary
     */
    private function assertSelfTest(string $name, array $result, int $expectedExit, array $summary): void
    {
        if ($result['exit'] !== $expectedExit) {
            throw new RuntimeException(sprintf(
                '%s: expected exit %d, got %d (stderr: %s)',
                $name,
                $expectedExit,
                $result['exit'],
                trim($result['stderr']),
            ));
        }

        if (!is_array($result['json'])) {
            throw new RuntimeException($name . ': child did not return JSON');
        }

        $actualSummary = $result['json']['summary'] ?? null;
        if (!is_array($actualSummary)) {
            throw new RuntimeException($name . ': JSON has no summary');
        }

        foreach ($summary as $status => $expected) {
            if (($actualSummary[$status] ?? null) !== $expected) {
                throw new RuntimeException(sprintf(
                    '%s: expected %s=%d, got %s',
                    $name,
                    $status,
                    $expected,
                    var_export($actualSummary[$status] ?? null, true),
                ));
            }
        }
    }

    private function encodeJson(array $payload): string
    {
        return json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}

$checker = new ThresholdChecker();
exit($checker->run($_SERVER['argv'] ?? []));
