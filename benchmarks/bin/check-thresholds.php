#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/HttpClientMetrics.php';
require_once dirname(__DIR__) . '/src/Stats.php';

use Renesans\Benchmarks\HttpClientMetrics;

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

    private const NOISY_LOAD_PER_CPU_THRESHOLD = 0.3;
    private const HIGH_STDEV_PERCENT = 25.0;

    private const USAGE = <<<'TEXT'
Использование: php bin/check-thresholds.php [опции]

Запуск без --quick определяет режим каждого отчёта по config.quick/config.mode.
Опции:
  --quick                Legacy override: quick-пороги только для отчётов без метаданных режима;
                         для отчётов с config.quick/config.mode игнорируется с предупреждением
  --file=FILE            Проверить только указанный отчёт (можно повторять или через запятую)
  --report-dir=DIR       Каталог с отчётами (по умолчанию benchmarks/results)
  --thresholds=FILE      Файл порогов (по умолчанию benchmarks/thresholds.json)
  --json                 Вывести результат в JSON
  --require-services     В CI: запрещать skipped/missing для сервисных групп (Redis/БД/поиск)
  --fail-on-noisy        Не понижать нарушения порогов на шумном хосте до WARN (жёсткий режим)
  --self-test            Прогнать встроенные проверки (режимы, ошибки/warnings, partial, allow_*, p99, rounds, JIT, noisy, деградация)
  --help, -h             Показать эту справку

Каждый порог обязан иметь quick_min_ops_per_sec и min_ops_per_sec.
Режим quick/full берётся из config.mode/config.quick отчёта; --quick — только legacy override.
Методическая валидация: JIT off и недостаточные повторы — FAIL; шумный хост, высокий stdev и
неполные legacy-метаданные — WARN. На шумном отчёте (noisy=true или load_per_cpu >= порога)
нарушения ops/p99/max_stdev_percent понижаются до WARN (если не задан --fail-on-noisy), а ошибки,
methodology/данные/сервисы остаются FAIL. На нормальном хосте нарушения ops/p99 остаются FAIL
даже при stdev > 25% (высокий stdev — только WARN-предупреждение; явный max_stdev_percent — FAIL).
p99-порог задаётся max_rtt_p99_ms (алиасы max_p99_ms, rtt_p99_ms, p99_ms), отдельный quick-лимит —
quick_max_rtt_p99_ms; max_stdev_percent задаёт жёсткий предел stdev записи.
TEXT;

    private const SERVICE_GROUPS = [
        'database', 'orm', 'mongodb', 'redis_cache', 'search', 'queue',
        'auth_storage', 'auth_production', 'oauth2_advanced', 'oauth2_redis',
        'two_factor_redis', 'webauthn_redis', 'rate_limit', 'scheduler',
    ];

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
            if ($options['requireServices'] === true) {
                foreach ($config['reports'] as $reportName => $entries) {
                    foreach ($entries as $index => $entry) {
                        if (in_array($entry['group'], self::SERVICE_GROUPS, true) && ($entry['allow_skipped'] || $entry['allow_missing'])) {
                            $config['reports'][$reportName][$index]['allow_skipped'] = false;
                            $config['reports'][$reportName][$index]['allow_missing'] = false;
                        }
                    }
                }
            }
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
            $runWarnings = [];
            $reportModes = [];
            foreach ($reports as $key => $report) {
                $modeResolution = $this->resolveReportQuick($key, $report, $options['quick'], $runWarnings);
                $reportModes[$key] = $report['exists']
                    ? ($report['mode'] ?? ($modeResolution['quick'] ? 'quick' : 'full'))
                    : 'missing';

                foreach ($report['issues'] as $issue) {
                    $checks[] = $issue;
                }
                if ($modeResolution['warning'] !== null) {
                    $checks[] = $this->makeReportCheck(
                        'WARN',
                        $key,
                        '__report_mode__',
                        $modeResolution['warning'],
                        true,
                    );
                }
                if ($report['exists']) {
                    foreach ($this->methodologyIssues($key, $report, $modeResolution['quick']) as $issue) {
                        $checks[] = $issue;
                    }
                }

                $thresholdFile = $this->canonicalReportKey($key);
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

                    $checks[] = $this->evaluate(
                        $key,
                        $entry,
                        $report,
                        $modeResolution['quick'],
                        $options['failOnNoisy'],
                    );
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
            'require_services' => $options['requireServices'],
            'fail_on_noisy' => $options['failOnNoisy'],
            'report_modes' => $reportModes,
            'warnings' => $runWarnings,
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
            'failOnNoisy' => false,
            'requireServices' => getenv('CI_REQUIRE_BENCH_SERVICES') === '1',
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

            if ($argument === '--require-services') {
                $options['requireServices'] = true;
                continue;
            }

            if ($argument === '--fail-on-noisy') {
                $options['failOnNoisy'] = true;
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
        if ($quickMinOps === null) {
            throw new ThresholdConfigException($prefix . ': quick_min_ops_per_sec обязателен для каждого порога');
        }
        if (!is_int($quickMinOps) && !is_float($quickMinOps)) {
            throw new ThresholdConfigException($prefix . ': quick_min_ops_per_sec должен быть числом');
        }
        if ($quickMinOps < 0) {
            throw new ThresholdConfigException($prefix . ': quick_min_ops_per_sec должен быть >= 0');
        }

        $maxP99 = $raw['max_rtt_p99_ms'] ?? $raw['max_p99_ms'] ?? $raw['max_latency_p99_ms'] ?? $raw['rtt_p99_ms'] ?? $raw['p99_ms'] ?? null;
        if ($maxP99 !== null) {
            if (!is_int($maxP99) && !is_float($maxP99)) {
                throw new ThresholdConfigException($prefix . ': max_rtt_p99_ms должен быть числом или null');
            }
            if ($maxP99 < 0) {
                throw new ThresholdConfigException($prefix . ': max_rtt_p99_ms должен быть >= 0');
            }
        }

        $quickMaxP99 = $raw['quick_max_rtt_p99_ms'] ?? null;
        if ($quickMaxP99 !== null) {
            if (!is_int($quickMaxP99) && !is_float($quickMaxP99)) {
                throw new ThresholdConfigException($prefix . ': quick_max_rtt_p99_ms должен быть числом или null');
            }
            if ($quickMaxP99 < 0) {
                throw new ThresholdConfigException($prefix . ': quick_max_rtt_p99_ms должен быть >= 0');
            }
        }

        $maxStdev = $raw['max_stdev_percent'] ?? null;
        if ($maxStdev !== null) {
            if (!is_int($maxStdev) && !is_float($maxStdev)) {
                throw new ThresholdConfigException($prefix . ': max_stdev_percent должен быть числом или null');
            }
            if ($maxStdev < 0) {
                throw new ThresholdConfigException($prefix . ': max_stdev_percent должен быть >= 0');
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
            'quick_min_ops_per_sec' => (float) $quickMinOps,
            'max_rtt_p99_ms' => $maxP99 === null ? null : (float) $maxP99,
            'quick_max_rtt_p99_ms' => $quickMaxP99 === null ? null : (float) $quickMaxP99,
            'max_stdev_percent' => $maxStdev === null ? null : (float) $maxStdev,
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
            return [
                'records' => [],
                'skipped' => [],
                'issues' => [],
                'partial' => false,
                'only' => null,
                'mode' => null,
                'exists' => false,
            ];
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
            $issues[] = $this->makeReportCheck(
                'FAIL',
                $key,
                '__report_failures__',
                'В отчёте есть failures: ' . count($raw['failures']),
                false,
                count($raw['failures']),
            );
        }

        if (isset($raw['leftover_servers']) && is_array($raw['leftover_servers']) && $raw['leftover_servers'] !== []) {
            $issues[] = $this->makeReportCheck(
                'FAIL',
                $key,
                '__leftover_servers__',
                'Остались серверные процессы: ' . count($raw['leftover_servers']),
                false,
                count($raw['leftover_servers']),
            );
        }

        $warnings = [];
        if (isset($raw['warnings']) && is_array($raw['warnings'])) {
            foreach ($raw['warnings'] as $warning) {
                if (is_string($warning) && trim($warning) !== '') {
                    $warnings[] = $warning;
                } elseif (!is_string($warning) && $warning !== null && $warning !== false && $warning !== 0) {
                    $warnings[] = (string) $warning;
                }
            }
        }
        if ($warnings !== []) {
            $preview = implode('; ', array_slice($warnings, 0, 3));
            if (strlen($preview) > 240) {
                $preview = substr($preview, 0, 240) . '...';
            }
            $issues[] = $this->makeReportCheck(
                'FAIL',
                $key,
                '__report_warnings__',
                'В отчёте есть warnings: ' . count($warnings) . ' (' . $preview . ')',
                false,
                count($warnings),
            );
        }

        foreach (['non_2xx', 'socket_errors'] as $field) {
            if (array_key_exists($field, $raw) && $this->hasErrorValue($raw[$field])) {
                $issues[] = $this->makeReportCheck(
                    'FAIL',
                    $key,
                    '__report_' . $field . '__',
                    'В отчёте есть ' . $field . ': ' . $this->formatErrorValue($raw[$field]),
                    false,
                    1,
                );
            }
        }

        $config = isset($raw['config']) && is_array($raw['config']) ? $raw['config'] : [];
        $mode = $this->resolveReportMode($key, $config, $issues);
        if ($mode !== null) {
            $mismatches = $this->modeParameterMismatches($key, $config, $mode);
            if ($mismatches !== []) {
                $issues[] = $this->makeReportCheck(
                    'FAIL',
                    $key,
                    '__report_mode_params__',
                    'Параметры отчёта не соответствуют заявленному режиму ' . $mode . ': ' . implode('; ', $mismatches),
                    false,
                );
            }
        }

        $partial = ($config['partial'] ?? false) === true;
        $only = null;
        if ($partial && isset($config['only']) && is_array($config['only'])) {
            $only = array_values(array_filter($config['only'], 'is_string'));
        }

        return [
            'records' => $records,
            'skipped' => $skipped,
            'issues' => $issues,
            'partial' => $partial,
            'only' => $only,
            'mode' => $mode,
            'exists' => true,
            'environment' => isset($raw['environment']) && is_array($raw['environment']) ? $raw['environment'] : [],
            'run_id' => isset($raw['run_id']) && is_string($raw['run_id']) ? $raw['run_id'] : null,
            'finished_at' => isset($raw['finished_at']) && is_string($raw['finished_at']) ? $raw['finished_at'] : null,
        ];
    }

    private function isReportNoisy(array $report): bool
    {
        $environment = $report['environment'] ?? [];
        if (!is_array($environment) || $environment === []) {
            return false;
        }
        if (($environment['noisy'] ?? false) === true) {
            return true;
        }
        if (!isset($environment['load_per_cpu']) || !is_numeric($environment['load_per_cpu'])) {
            return false;
        }
        $threshold = self::NOISY_LOAD_PER_CPU_THRESHOLD;
        if (
            isset($environment['noisy_threshold_load_per_cpu'])
            && is_numeric($environment['noisy_threshold_load_per_cpu'])
            && (float) $environment['noisy_threshold_load_per_cpu'] > 0.0
        ) {
            $threshold = (float) $environment['noisy_threshold_load_per_cpu'];
        }

        return (float) $environment['load_per_cpu'] >= $threshold;
    }

    private function noisyReason(array $report): string
    {
        $environment = $report['environment'] ?? [];
        if (!is_array($environment)) {
            return 'noisy=true';
        }
        if (is_string($environment['noisy_reason'] ?? null) && trim($environment['noisy_reason']) !== '') {
            return $environment['noisy_reason'];
        }
        if (isset($environment['load_per_cpu']) && is_numeric($environment['load_per_cpu'])) {
            return sprintf('load_per_cpu=%s', (string) $environment['load_per_cpu']);
        }

        return 'noisy=true';
    }

    private function methodologyIssues(string $key, array $report, bool $quick): array
    {
        $issues = [];
        $environment = $report['environment'] ?? [];
        $records = $report['records'] ?? [];
        $requiredRounds = $quick ? 3 : 5;

        if (is_array($environment) && $environment !== []) {
            $jitOn = $environment['opcache_jit_on'] ?? null;
            $jitSetting = $environment['opcache_jit'] ?? null;
            $opcache = is_array($environment['opcache'] ?? null) ? $environment['opcache'] : [];
            if (array_key_exists('jit_on', $opcache)) {
                $jitOn = $opcache['jit_on'];
            }
            if (($jitOn === false) || (is_string($jitSetting) && in_array(strtolower($jitSetting), ['disable', 'off', '0'], true))) {
                $issues[] = $this->makeReportCheck(
                    'FAIL',
                    $key,
                    '__report_jit__',
                    'JIT выключен по фактическим метаданным окружения (opcache_jit_on=false/opcache_jit=disable)',
                    false,
                );
            }

            if ($this->isReportNoisy($report)) {
                $issues[] = $this->makeReportCheck(
                    'WARN',
                    $key,
                    '__report_noisy__',
                    'Отчёт снят на шумном хосте: ' . $this->noisyReason($report),
                    true,
                );
            }

            if ($report['run_id'] === null || $report['finished_at'] === null) {
                $issues[] = $this->makeReportCheck(
                    'WARN',
                    $key,
                    '__report_provenance__',
                    'Отсутствуют run_id/finished_at — отчёт не привязан к запуску',
                    true,
                );
            }

            if (!isset($environment['sapi']) || !isset($environment['zts'])) {
                $issues[] = $this->makeReportCheck(
                    'WARN',
                    $key,
                    '__report_environment__',
                    'Неполные метаданные окружения (sapi/zts)',
                    true,
                );
            }
        }

        $roundsSeen = 0;
        $tooFewRounds = 0;
        $highStdev = 0;
        $syntheticRounds = 0;
        $singleRunRecords = 0;
        $missingStdev = 0;
        foreach ($records as $record) {
            if (!is_array($record) || ($record['skipped'] ?? false) === true) {
                continue;
            }
            if (($record['synthetic_rounds'] ?? false) === true) {
                $syntheticRounds++;
                continue;
            }
            $declaredSingleRun = ($record['repeatable'] ?? null) === false || ($record['single_run'] ?? false) === true;
            if ($declaredSingleRun) {
                $singleRunRecords++;
                if (array_key_exists('rounds', $record) && is_numeric($record['rounds']) && (int) $record['rounds'] > 1) {
                    $syntheticRounds++;
                }
                continue;
            }
            if (array_key_exists('rounds', $record) && is_numeric($record['rounds'])) {
                $roundsSeen++;
                $rounds = (int) $record['rounds'];
                if ($rounds < $requiredRounds) {
                    $tooFewRounds++;
                }
                if ($rounds > 1 && (!array_key_exists('stdev_percent', $record) || $record['stdev_percent'] === null || !is_numeric($record['stdev_percent']))) {
                    $missingStdev++;
                }
            }
            if (isset($record['stdev_percent']) && is_numeric($record['stdev_percent']) && (float) $record['stdev_percent'] > self::HIGH_STDEV_PERCENT) {
                $highStdev++;
            }
        }

        if ($syntheticRounds > 0) {
            $issues[] = $this->makeReportCheck(
                'FAIL',
                $key,
                '__report_synthetic_rounds__',
                sprintf('Фабрикованные/синтетические повторы: %d записей', $syntheticRounds),
                false,
            );
        }

        if ($singleRunRecords > 0) {
            $issues[] = $this->makeReportCheck(
                'WARN',
                $key,
                '__report_single_run__',
                sprintf('%d записей помечены как одиночный запуск (repeatable=false/single_run, rounds=1, stdev_percent=null)', $singleRunRecords),
                true,
            );
        }

        if ($missingStdev > 0) {
            $issues[] = $this->makeReportCheck(
                'FAIL',
                $key,
                '__report_stdev_missing__',
                sprintf('%d записей с rounds > 1 не содержат числовой stdev_percent', $missingStdev),
                false,
            );
        }

        if ($records !== [] && $roundsSeen > 0 && $tooFewRounds > 0) {
            $issues[] = $this->makeReportCheck(
                'FAIL',
                $key,
                '__report_rounds__',
                sprintf('Недостаточно повторов: %d записей имеют rounds < %d для режима %s', $tooFewRounds, $requiredRounds, $quick ? 'quick' : 'full'),
                false,
            );
        } elseif ($records !== [] && $roundsSeen === 0 && $singleRunRecords === 0 && $syntheticRounds === 0 && $environment !== []) {
            $issues[] = $this->makeReportCheck(
                'WARN',
                $key,
                '__report_rounds__',
                'Записи отчёта не содержат поле rounds (legacy-отчёт без повторов/статистики)',
                true,
            );
        }

        if ($highStdev > 0) {
            $issues[] = $this->makeReportCheck(
                'WARN',
                $key,
                '__report_stdev__',
                sprintf('%d записей имеют stdev_percent > 25%%', $highStdev),
                true,
            );
        }

        return $issues;
    }

    private function makeReportCheck(
        string $status,
        string $file,
        string $benchmark,
        string $message,
        bool $allowed,
        ?int $errors = null,
    ): array {
        return [
            'status' => $status,
            'file' => $file,
            'benchmark' => $benchmark,
            'runtime' => null,
            'group' => null,
            'mode' => null,
            'min_ops_per_sec' => null,
            'ops_per_sec' => null,
            'max_errors' => 0,
            'errors' => $errors,
            'max_memory_peak_bytes' => null,
            'memory_peak_bytes' => null,
            'max_rtt_p99_ms' => null,
            'rtt_p99_ms' => null,
            'allowed' => $allowed,
            'message' => $message,
        ];
    }

    private function resolveReportQuick(string $key, array $report, bool $cliQuick, array &$warnings): array
    {
        if (!$report['exists']) {
            return ['quick' => $cliQuick, 'warning' => null];
        }

        if ($report['mode'] !== null) {
            $quick = $report['mode'] === 'quick';
            if ($cliQuick) {
                $warnings[] = $key . ': --quick игнорируется, режим взят из метаданных отчёта (' . $report['mode'] . ')';
            }

            return ['quick' => $quick, 'warning' => null];
        }

        if ($cliQuick) {
            $warnings[] = $key . ': метаданные режима отсутствуют, применён legacy --quick override';

            return [
                'quick' => true,
                'warning' => 'метаданные режима отсутствуют; применён legacy --quick override (quick-пороги)',
            ];
        }

        $warnings[] = $key . ': метаданные режима отсутствуют, используются full-пороги';

        return [
            'quick' => false,
            'warning' => 'метаданные режима отсутствуют; использованы full-пороги (безопасный fallback)',
        ];
    }

    private function resolveReportMode(string $key, array $config, array &$issues): ?string
    {
        $hasQuick = array_key_exists('quick', $config) && $config['quick'] !== null;
        $quick = null;
        if ($hasQuick) {
            if (!is_bool($config['quick'])) {
                $issues[] = $this->makeReportCheck(
                    'FAIL',
                    $key,
                    '__report_mode__',
                    'config.quick должен быть boolean',
                    false,
                );

                return null;
            }
            $quick = $config['quick'];
        }

        $mode = null;
        $rawMode = $config['mode'] ?? null;
        if (is_string($rawMode) && ($rawMode === 'quick' || $rawMode === 'full')) {
            $mode = $rawMode;
        }

        if ($mode !== null && $quick !== null) {
            if (($mode === 'quick') !== $quick) {
                $issues[] = $this->makeReportCheck(
                    'FAIL',
                    $key,
                    '__report_mode__',
                    sprintf(
                        'config.mode=%s не соответствует config.quick=%s',
                        $mode,
                        $quick ? 'true' : 'false',
                    ),
                    false,
                );

                return null;
            }

            return $mode;
        }

        if ($mode !== null) {
            return $mode;
        }

        if ($quick !== null) {
            return $quick ? 'quick' : 'full';
        }

        return null;
    }

    private function modeParameterMismatches(string $key, array $config, string $mode): array
    {
        $base = basename($key);
        $quick = $mode === 'quick';
        $mismatches = [];

        if ($base === 'latest.json') {
            $quickLimits = [
                'connections' => 50,
                'timer_ops' => 20000,
                'defer_ops' => 100000,
                'coroutines' => 200,
                'rounds' => 50,
                'pingpong_requests' => 2000,
            ];
            $duration = $this->configDurationSeconds($config, 'duration');
            if ($duration !== null) {
                if ($quick && $duration > 2.0) {
                    $mismatches[] = sprintf('duration=%ss (quick: 2s)', $this->formatNumber($duration));
                } elseif (!$quick && $duration <= 2.0) {
                    $mismatches[] = sprintf('duration=%ss соответствует quick (full: 10s)', $this->formatNumber($duration));
                }
            }
            foreach ($quickLimits as $field => $quickLimit) {
                if (!array_key_exists($field, $config) || !is_int($config[$field])) {
                    continue;
                }
                $value = $config[$field];
                if ($quick && $value > $quickLimit) {
                    $mismatches[] = sprintf('%s=%d (quick <= %d)', $field, $value, $quickLimit);
                } elseif (!$quick && $value <= $quickLimit) {
                    $mismatches[] = sprintf('%s=%d соответствует quick (quick <= %d)', $field, $value, $quickLimit);
                }
            }

            return $mismatches;
        }

        if (str_starts_with($base, 'servers')) {
            $duration = $this->configDurationSeconds($config, 'duration');
            if ($duration !== null) {
                if ($quick && $duration > 2.0) {
                    $mismatches[] = sprintf('duration=%ss (quick: 2s)', $this->formatNumber($duration));
                } elseif (!$quick && $duration <= 2.0) {
                    $mismatches[] = sprintf('duration=%ss соответствует quick (full: 10s)', $this->formatNumber($duration));
                }
            }
            $quickLimits = [
                'connections' => 50,
                'ws_clients' => 50,
                'ws_messages' => 100,
            ];
            foreach ($quickLimits as $field => $quickLimit) {
                if (!array_key_exists($field, $config) || !is_int($config[$field])) {
                    continue;
                }
                $value = $config[$field];
                if ($quick && $value > $quickLimit) {
                    $mismatches[] = sprintf('%s=%d (quick <= %d)', $field, $value, $quickLimit);
                } elseif (!$quick && $value <= $quickLimit) {
                    $mismatches[] = sprintf('%s=%d соответствует quick (quick <= %d)', $field, $value, $quickLimit);
                }
            }
            if (array_key_exists('ws_duration', $config) && is_numeric($config['ws_duration'])) {
                $wsDuration = (float) $config['ws_duration'];
                if ($quick && $wsDuration > 5.0) {
                    $mismatches[] = sprintf('ws_duration=%ss (quick <= 5s)', $this->formatNumber($wsDuration));
                } elseif (!$quick && $wsDuration <= 5.0) {
                    $mismatches[] = sprintf('ws_duration=%ss соответствует quick (full > 5s)', $this->formatNumber($wsDuration));
                }
            }

            return $mismatches;
        }

        if (str_starts_with($base, 'http-client')) {
            return $this->numericModeMismatches($config, $quick, [
                'requests' => 5000,
                'concurrency' => 20,
                'warmup' => 50,
            ]);
        }

        if (str_starts_with($base, 'http2')) {
            return $this->numericModeMismatches($config, $quick, [
                'requests' => 2000,
                'concurrency' => 10,
                'warmup' => 20,
            ]);
        }

        if (str_starts_with($base, 'http-features')) {
            return $this->numericModeMismatches($config, $quick, [
                'requests' => 400,
                'warmup' => 20,
            ]);
        }

        return $mismatches;
    }

    private function numericModeMismatches(array $config, bool $quick, array $quickLimits): array
    {
        $mismatches = [];
        foreach ($quickLimits as $field => $quickLimit) {
            if (!array_key_exists($field, $config) || !is_int($config[$field])) {
                continue;
            }
            $value = $config[$field];
            if ($quick && $value > $quickLimit) {
                $mismatches[] = sprintf('%s=%d (quick <= %d)', $field, $value, $quickLimit);
            } elseif (!$quick && $value <= $quickLimit) {
                $mismatches[] = sprintf('%s=%d соответствует quick (quick <= %d)', $field, $value, $quickLimit);
            }
        }

        return $mismatches;
    }

    private function configDurationSeconds(array $config, string $key): ?float
    {
        $value = $config[$key] ?? null;
        if (!is_string($value)) {
            return null;
        }
        if (preg_match('/^(\d+(?:\.\d+)?)(ms|s|m|h)$/', trim($value), $m) !== 1) {
            return null;
        }

        return (float) $m[1] * match ($m[2]) {
            'ms' => 0.001,
            'm' => 60.0,
            'h' => 3600.0,
            default => 1.0,
        };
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

    private function evaluate(string $file, array $threshold, array $report, bool $quick, bool $failOnNoisy): array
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
            'mode' => $quick ? 'quick' : 'full',
            'min_ops_per_sec' => $quick && $threshold['quick_min_ops_per_sec'] !== null
                ? $threshold['quick_min_ops_per_sec']
                : $threshold['min_ops_per_sec'],
            'ops_per_sec' => null,
            'max_errors' => $threshold['max_errors'],
            'errors' => null,
            'max_memory_peak_bytes' => $threshold['max_memory_peak_bytes'],
            'memory_peak_bytes' => null,
            'max_rtt_p99_ms' => $quick && $threshold['quick_max_rtt_p99_ms'] !== null
                ? $threshold['quick_max_rtt_p99_ms']
                : $threshold['max_rtt_p99_ms'],
            'rtt_p99_ms' => null,
            'max_stdev_percent' => $threshold['max_stdev_percent'],
            'stdev_percent' => null,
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
        $errors = array_key_exists('errors', $record) ? $this->extractNumber($record, 'errors') : null;
        $base['errors'] = $errors;
        $memory = $this->extractNumber($record, 'peak_delta_bytes');
        if ($memory === null) {
            $memory = $this->extractNumber($record, 'memory_peak_bytes');
        }
        $base['memory_peak_bytes'] = $memory;
        $rttP99 = $this->extractNumber($record, 'rtt_p99_ms')
            ?? $this->extractNumber($record, 'latency_p99_ms')
            ?? $this->extractNumber($record, 'p99_ms');
        $base['rtt_p99_ms'] = $rttP99;
        $stdev = null;
        if (array_key_exists('stdev_percent', $record) && $record['stdev_percent'] !== null) {
            $stdev = $this->extractNumber($record, 'stdev_percent');
        }
        $base['stdev_percent'] = $stdev;

        $reportNoisy = $this->isReportNoisy($report);
        $noisyDowngrade = $reportNoisy && !$failOnNoisy;

        $violations = [];
        $metricViolations = [];
        $stabilityViolations = [];
        if (
            isset($record['mode']) && is_string($record['mode'])
            && in_array($record['mode'], ['quick', 'full'], true)
            && $record['mode'] !== $base['mode']
        ) {
            $violations[] = sprintf('режим записи %s не соответствует режиму отчёта %s', $record['mode'], $base['mode']);
        }
        if (array_key_exists('quick', $record) && is_bool($record['quick']) && $record['quick'] !== ($base['mode'] === 'quick')) {
            $violations[] = sprintf('quick=%s не соответствует режиму отчёта %s', $record['quick'] ? 'true' : 'false', $base['mode']);
        }
        $declaredSingleRun = ($record['repeatable'] ?? null) === false || ($record['single_run'] ?? false) === true;
        if (($record['synthetic_rounds'] ?? false) === true) {
            $violations[] = 'synthetic_rounds=true (фабрикованные повторы запрещены)';
        }
        if (isset($record['rounds']) && is_numeric($record['rounds'])) {
            $requiredRounds = $base['mode'] === 'quick' ? 3 : 5;
            $rounds = (int) $record['rounds'];
            if ($declaredSingleRun) {
                if ($rounds > 1) {
                    $violations[] = sprintf('declared single-run запись имеет rounds=%d', $rounds);
                }
                if (array_key_exists('stdev_percent', $record) && $record['stdev_percent'] !== null) {
                    $violations[] = 'declared single-run запись не должна содержать stdev_percent';
                }
            } else {
                if ($rounds < $requiredRounds) {
                    $violations[] = sprintf('rounds %d < %d для режима %s', $rounds, $requiredRounds, $base['mode']);
                }
                if ($rounds > 1 && (!array_key_exists('stdev_percent', $record) || $record['stdev_percent'] === null || !is_numeric($record['stdev_percent']))) {
                    $violations[] = 'rounds > 1 без числового stdev_percent (неизвестна дисперсия)';
                }
            }
        } elseif ($declaredSingleRun) {
            if (array_key_exists('stdev_percent', $record) && $record['stdev_percent'] !== null) {
                $violations[] = 'declared single-run запись не должна содержать stdev_percent';
            }
        }
        if ($ops === null) {
            $violations[] = 'отсутствует метрика ops_per_sec/requests_per_sec';
        } elseif ($ops < $base['min_ops_per_sec']) {
            $metricViolations[] = sprintf(
                'ops/sec %.2f ниже порога %.2f',
                $ops,
                $base['min_ops_per_sec'],
            );
        }

        $recordWarnings = $this->extractWarningMessages($record);
        if ($recordWarnings !== []) {
            $violations[] = 'warnings: ' . implode('; ', $recordWarnings);
        }

        if (array_key_exists('non_2xx', $record) && $this->hasErrorValue($record['non_2xx'])) {
            $violations[] = 'non_2xx: ' . $this->formatErrorValue($record['non_2xx']);
        }

        if (array_key_exists('socket_errors', $record) && $this->hasErrorValue($record['socket_errors'])) {
            $violations[] = 'socket_errors: ' . $this->formatErrorValue($record['socket_errors']);
        }

        $expectsErrors = $this->recordExpectsErrors($record);
        if ($expectsErrors && !array_key_exists('errors', $record)) {
            $violations[] = 'отсутствует поле errors (ошибки неизвестны)';
        } elseif (array_key_exists('errors', $record) && $errors === null) {
            $violations[] = 'некорректное поле errors';
        } elseif ($errors !== null && $errors > $base['max_errors']) {
            $violations[] = sprintf('errors %s > %d', $this->formatNumber($errors), $base['max_errors']);
        }

        if ($memory !== null && $base['max_memory_peak_bytes'] !== null && $memory > $base['max_memory_peak_bytes']) {
            $violations[] = sprintf(
                'memory_peak_bytes %s > %d',
                $this->formatNumber($memory),
                $base['max_memory_peak_bytes'],
            );
        }

        if ($base['max_rtt_p99_ms'] !== null) {
            if ($rttP99 === null) {
                $violations[] = 'отсутствует rtt_p99_ms/latency_p99_ms для p99-порога';
            } elseif ($rttP99 > $base['max_rtt_p99_ms']) {
                $metricViolations[] = sprintf('p99 %.4f ms > %.4f ms', $rttP99, $base['max_rtt_p99_ms']);
            }
        }

        if ($base['max_stdev_percent'] !== null) {
            if ($stdev === null) {
                $violations[] = 'отсутствует stdev_percent для порога стабильности';
            } elseif ($stdev > $base['max_stdev_percent']) {
                $stabilityViolations[] = sprintf('stdev %.2f%% > %.2f%%', $stdev, $base['max_stdev_percent']);
            }
        }

        if ($violations === [] && $metricViolations === [] && $stabilityViolations === []) {
            return $this->makeCheck('PASS', $base, true, $this->formatPassDetail($base));
        }

        if ($threshold['warn_only']) {
            $message = implode('; ', array_merge($violations, $metricViolations, $stabilityViolations));

            return $this->makeCheck('WARN', $base, true, $message . ' (warn_only)');
        }

        $warnViolations = [];
        $failViolations = $violations;

        if ($noisyDowngrade) {
            $warnViolations = array_merge($warnViolations, $metricViolations, $stabilityViolations);
        } else {
            $failViolations = array_merge($failViolations, $metricViolations, $stabilityViolations);
        }

        if ($failViolations !== []) {
            $message = implode('; ', $failViolations);
            if ($warnViolations !== []) {
                $message .= '; понижено до WARN: ' . implode('; ', $warnViolations);
            }

            return $this->makeCheck('FAIL', $base, false, $message);
        }

        return $this->makeCheck(
            'WARN',
            $base,
            true,
            implode('; ', $warnViolations) . ' (понижено до WARN: шумный хост — ' . $this->noisyReason($report) . ')',
        );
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

    private function extractWarningMessages(array $record): array
    {
        if (!array_key_exists('warnings', $record)) {
            return [];
        }

        $raw = $record['warnings'];
        if (is_string($raw)) {
            $raw = trim($raw) === '' ? [] : [$raw];
        }
        if (!is_array($raw)) {
            return $this->hasErrorValue($raw) ? [$this->formatErrorValue($raw)] : [];
        }

        $messages = [];
        foreach ($raw as $warning) {
            if (is_string($warning) && trim($warning) !== '') {
                $messages[] = $warning;
            } elseif (!is_string($warning) && $warning !== null && $warning !== false && $warning !== 0) {
                $messages[] = (string) $warning;
            }
        }

        return $messages;
    }

    private function recordExpectsErrors(array $record): bool
    {
        if (($record['tool'] ?? null) === 'wrk') {
            return true;
        }

        foreach (['errors', 'non_2xx', 'socket_errors'] as $field) {
            if (array_key_exists($field, $record)) {
                return true;
            }
        }

        $runtime = $record['runtime'] ?? null;
        if (is_string($runtime) && str_contains($runtime, 'http')) {
            return true;
        }

        $benchmark = $record['benchmark'] ?? null;

        return is_string($benchmark) && preg_match(
            '/^(http_(?:basic|framework)|http2_(?:sequential|concurrent|multiplex|push|tls_sequential|tls_concurrent|multiplex_tls)|http_client_.*|ws_echo_.*|compression_(?:identity|gzip|zstd|brotli)|cache_(?:hit|miss))$/',
            $benchmark,
        ) === 1;
    }

    private function hasErrorValue(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }
        if (is_int($value) || is_float($value)) {
            return $value > 0;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || $trimmed === '0') {
                return false;
            }
            if (is_numeric($trimmed)) {
                return (float) $trimmed > 0.0;
            }

            return true;
        }
        if (is_array($value)) {
            return $value !== [];
        }

        return true;
    }

    private function formatErrorValue(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_int($value) || is_float($value)) {
            return $this->formatNumber((float) $value);
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'unknown';
    }

    private function makeCheck(string $status, array $base, bool $allowed, string $message): array
    {
        return [
            'status' => $status,
            'file' => $base['file'],
            'benchmark' => $base['benchmark'],
            'runtime' => $base['runtime'],
            'group' => $base['group'],
            'mode' => $base['mode'],
            'min_ops_per_sec' => $base['min_ops_per_sec'],
            'ops_per_sec' => $base['ops_per_sec'],
            'max_errors' => $base['max_errors'],
            'errors' => $base['errors'],
            'max_memory_peak_bytes' => $base['max_memory_peak_bytes'],
            'memory_peak_bytes' => $base['memory_peak_bytes'],
            'max_rtt_p99_ms' => $base['max_rtt_p99_ms'],
            'rtt_p99_ms' => $base['rtt_p99_ms'],
            'max_stdev_percent' => $base['max_stdev_percent'],
            'stdev_percent' => $base['stdev_percent'],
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
            $base['errors'] === null ? '0' : $this->formatNumber($base['errors']),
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
        $modes = [];
        foreach ($result['report_modes'] as $file => $mode) {
            $modes[] = $file . '=' . $mode;
        }
        fwrite(STDOUT, 'Режим: по метаданным отчётов (' . (implode(', ', $modes) ?: 'нет') . ')' . PHP_EOL);
        if ($options['quick']) {
            fwrite(STDOUT, 'CLI --quick: legacy override только для отчётов без метаданных режима' . PHP_EOL);
        }
        foreach ($result['warnings'] as $warning) {
            fwrite(STDOUT, 'Предупреждение: ' . $warning . PHP_EOL);
        }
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
                    ['benchmark' => 'bench_b', 'group' => 'g2', 'min_ops_per_sec' => 10, 'quick_min_ops_per_sec' => 5, 'allow_skipped' => true],
                    ['benchmark' => 'bench_c', 'group' => 'g1', 'min_ops_per_sec' => 20, 'quick_min_ops_per_sec' => 10, 'allow_missing' => true],
                ],
                'latest.json' => [
                    ['benchmark' => 'tcp_echo', 'runtime' => 'renesans', 'min_ops_per_sec' => 100, 'quick_min_ops_per_sec' => 50],
                ],
                'http-client-latest.json' => [
                    ['benchmark' => 'http_client_sequential', 'runtime' => 'renesans/http-client', 'min_ops_per_sec' => 100, 'quick_min_ops_per_sec' => 50],
                ],
            ],
        ];
        $thresholdsPath = $directory . '/thresholds.json';
        file_put_contents($thresholdsPath, json_encode($thresholds, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $write = static function (string $name, array $report) use ($directory): void {
            file_put_contents($directory . '/' . $name, json_encode($report, JSON_THROW_ON_ERROR));
        };

        $partialPass = [
            'config' => ['quick' => true, 'only' => ['g1'], 'partial' => true, 'timeout' => 120],
            'records' => [
                ['benchmark' => 'bench_a', 'group' => 'g1', 'ops_per_sec' => 75, 'errors' => 0],
            ],
            'failures' => [],
        ];
        $write('packages-g1-latest.json', $partialPass);

        $quickPass = [
            'config' => ['quick' => true, 'partial' => false],
            'records' => [
                ['benchmark' => 'bench_a', 'group' => 'g1', 'ops_per_sec' => 75, 'errors' => 0],
                ['benchmark' => 'bench_b', 'group' => 'g2', 'skipped' => true, 'reason' => 'service unavailable'],
            ],
            'failures' => [],
        ];
        $write('packages-latest.json', $quickPass);

        $fullBelowQuickAbove = [
            'config' => ['quick' => false, 'partial' => false],
            'records' => [
                ['benchmark' => 'bench_a', 'group' => 'g1', 'ops_per_sec' => 80, 'errors' => 0],
                ['benchmark' => 'bench_b', 'group' => 'g2', 'skipped' => true, 'reason' => 'service unavailable'],
            ],
            'failures' => [],
        ];

        $legacyReport = [
            'config' => ['partial' => false],
            'records' => [
                ['benchmark' => 'bench_a', 'group' => 'g1', 'ops_per_sec' => 80, 'errors' => 0],
                ['benchmark' => 'bench_b', 'group' => 'g2', 'skipped' => true, 'reason' => 'service unavailable'],
            ],
            'failures' => [],
        ];

        try {
            $this->assertSelfTest(
                'partial report passes quick metadata without --quick',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-g1-latest.json', false),
                0,
                ['PASS' => 1, 'MISSING' => 1, 'FAIL' => 0, 'WARN' => 0],
            );

            $partialWithCliQuick = $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-g1-latest.json', true);
            $this->assertSelfTest(
                'partial report passes quick metadata with --quick ignored',
                $partialWithCliQuick,
                0,
                ['PASS' => 1, 'MISSING' => 1, 'FAIL' => 0, 'WARN' => 0],
            );
            $this->assertSelfTestWarning(
                'metadata report warns that --quick is ignored',
                $partialWithCliQuick,
                '--quick игнорируется',
            );

            $partialFail = $partialPass;
            $partialFail['records'][0]['ops_per_sec'] = 40;
            $write('packages-g1-latest.json', $partialFail);
            $this->assertSelfTest(
                'partial report fails below quick threshold',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-g1-latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 1, 'FAIL' => 1],
            );

            $write('packages-g1-latest.json', $partialPass);

            $this->assertSelfTest(
                'quick report without --quick uses quick thresholds',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                0,
                ['PASS' => 1, 'MISSING' => 2, 'FAIL' => 0, 'WARN' => 0],
            );

            $write('packages-latest.json', $fullBelowQuickAbove);
            $this->assertSelfTest(
                'full report with metadata ignores CLI --quick and uses full thresholds',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', true),
                1,
                ['PASS' => 0, 'MISSING' => 2, 'FAIL' => 1, 'WARN' => 0],
            );

            $this->assertSelfTest(
                'full report with metadata uses full thresholds without --quick',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 2, 'FAIL' => 1, 'WARN' => 0],
            );

            $write('packages-latest.json', $legacyReport);
            $this->assertSelfTest(
                'legacy report without metadata falls back to full thresholds with warning',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 2, 'FAIL' => 1, 'WARN' => 1],
            );

            $this->assertSelfTest(
                'legacy report accepts explicit --quick override with warning',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', true),
                0,
                ['PASS' => 1, 'MISSING' => 2, 'FAIL' => 0, 'WARN' => 1],
            );

            $modeConflict = $legacyReport;
            $modeConflict['config'] = ['quick' => false, 'mode' => 'quick', 'partial' => false];
            $modeConflict['records'][0]['ops_per_sec'] = 120;
            $write('packages-latest.json', $modeConflict);
            $this->assertSelfTest(
                'conflicting config.quick and config.mode produce FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', true),
                1,
                ['PASS' => 1, 'MISSING' => 2, 'FAIL' => 1, 'WARN' => 1],
            );

            $reportWithWarnings = $quickPass;
            $reportWithWarnings['warnings'] = ['forced warning'];
            $write('packages-latest.json', $reportWithWarnings);
            $this->assertSelfTest(
                'top-level warnings produce FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['PASS' => 1, 'MISSING' => 2, 'FAIL' => 1],
            );

            $recordWithWarnings = $quickPass;
            $recordWithWarnings['records'][0]['ops_per_sec'] = 120;
            $recordWithWarnings['records'][0]['warnings'] = ['reported issue'];
            $write('packages-latest.json', $recordWithWarnings);
            $this->assertSelfTest(
                'record warnings produce FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 2, 'FAIL' => 1],
            );

            $recordWithNon2xx = $quickPass;
            $recordWithNon2xx['records'][0]['ops_per_sec'] = 120;
            $recordWithNon2xx['records'][0]['non_2xx'] = 5;
            $write('packages-latest.json', $recordWithNon2xx);
            $this->assertSelfTest(
                'record non_2xx produces FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 2, 'FAIL' => 1],
            );

            $recordWithSocketErrors = $quickPass;
            $recordWithSocketErrors['records'][0]['ops_per_sec'] = 120;
            $recordWithSocketErrors['records'][0]['socket_errors'] = 'connect 2 read 0 timeout 0';
            $write('packages-latest.json', $recordWithSocketErrors);
            $this->assertSelfTest(
                'record socket_errors produces FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 2, 'FAIL' => 1],
            );

            $write('packages-latest.json', $quickPass);
            $withFailures = $quickPass;
            $withFailures['failures'] = [['group' => 'g1', 'reason' => 'boom']];
            $write('packages-latest.json', $withFailures);
            $this->assertSelfTest(
                'report failures produce FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['PASS' => 1, 'MISSING' => 2, 'FAIL' => 1],
            );

            $wrkConfig = [
                'quick' => true,
                'duration' => '2s',
                'connections' => 50,
                'timer_ops' => 20000,
                'defer_ops' => 100000,
                'coroutines' => 200,
                'rounds' => 50,
                'pingpong_requests' => 2000,
            ];
            $wrkWithoutErrors = [
                'config' => $wrkConfig,
                'results' => [
                    [
                        'benchmark' => 'tcp_echo',
                        'runtime' => 'renesans',
                        'requests_per_sec' => 1000,
                        'tool' => 'wrk',
                    ],
                ],
            ];
            $write('latest.json', $wrkWithoutErrors);
            $this->assertSelfTest(
                'wrk record without errors field produces FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 0, 'FAIL' => 1],
            );

            $wrkWithErrors = $wrkWithoutErrors;
            $wrkWithErrors['results'][0]['errors'] = 0;
            $write('latest.json', $wrkWithErrors);
            $this->assertSelfTest(
                'wrk record with errors field passes',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'latest.json', false),
                0,
                ['PASS' => 1, 'MISSING' => 0, 'FAIL' => 0],
            );

            $httpClientReport = [
                'config' => ['quick' => true, 'requests' => 5000, 'concurrency' => 20, 'warmup' => 50],
                'records' => [
                    [
                        'benchmark' => 'http_client_sequential',
                        'runtime' => 'renesans/http-client',
                        'ops_per_sec' => 1000,
                        'attempts' => 10,
                        'successful' => 5,
                        'errors' => 5,
                    ],
                ],
                'warnings' => [],
            ];
            $write('http-client-latest.json', $httpClientReport);
            $this->assertSelfTest(
                'http client record with errors fails despite high ops',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'http-client-latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 0, 'FAIL' => 1],
            );

            $metrics = HttpClientMetrics::summarize([10.0, 20.0, 30.0], 1.0, 10, 7);
            $this->assertSelfTestValue('http client ops uses successful requests only', 3.0, $metrics['ops_per_sec']);
            $this->assertSelfTestValue('http client attempts reported separately', 10, $metrics['attempts']);
            $this->assertSelfTestValue('http client errors reported separately', 7, $metrics['errors']);
            $this->assertSelfTestValue('http client successful count', 3, $metrics['successful']);

            $degraded25 = $fullBelowQuickAbove;
            $degraded25['records'][0]['ops_per_sec'] = 75;
            $write('packages-latest.json', $degraded25);
            $this->assertSelfTest(
                'synthetic -25% degradation fails full threshold',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 2, 'FAIL' => 1],
            );

            $degraded50 = $fullBelowQuickAbove;
            $degraded50['records'][0]['ops_per_sec'] = 50;
            $write('packages-latest.json', $degraded50);
            $this->assertSelfTest(
                'synthetic -50% degradation fails full threshold',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['PASS' => 0, 'MISSING' => 2, 'FAIL' => 1],
            );

            $latencyThresholds = $thresholds;
            $latencyThresholds['reports']['packages-latest.json'][] = [
                'benchmark' => 'bench_latency',
                'group' => 'g3',
                'min_ops_per_sec' => 100,
                'quick_min_ops_per_sec' => 50,
                'max_rtt_p99_ms' => 20.0,
            ];
            $latencyThresholdsPath = $directory . '/thresholds-latency.json';
            file_put_contents($latencyThresholdsPath, json_encode($latencyThresholds, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $latencyBase = $quickPass;
            $latencyBase['records'][] = ['benchmark' => 'bench_latency', 'group' => 'g3', 'ops_per_sec' => 120, 'rtt_p99_ms' => 25.0, 'rounds' => 3, 'stdev_percent' => 5.0, 'quick' => true, 'mode' => 'quick', 'errors' => 0];
            $write('packages-latest.json', $latencyBase);
            $this->assertSelfTest(
                'p99 latency above threshold fails',
                $this->runSelfTestCommand($latencyThresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['FAIL' => 1],
            );
            $latencyBase['records'][count($latencyBase['records']) - 1]['rtt_p99_ms'] = 15.0;
            $write('packages-latest.json', $latencyBase);
            $this->assertSelfTest(
                'p99 latency within threshold passes',
                $this->runSelfTestCommand($latencyThresholdsPath, $directory, 'packages-latest.json', false),
                0,
                ['FAIL' => 0],
            );

            $quickP99Thresholds = $thresholds;
            $quickP99Thresholds['reports']['packages-latest.json'][] = [
                'benchmark' => 'bench_quick_p99',
                'group' => 'g3',
                'min_ops_per_sec' => 100,
                'quick_min_ops_per_sec' => 50,
                'max_rtt_p99_ms' => 20.0,
                'quick_max_rtt_p99_ms' => 50.0,
                'max_stdev_percent' => 35.0,
            ];
            $quickP99ThresholdsPath = $directory . '/thresholds-quick-p99.json';
            file_put_contents($quickP99ThresholdsPath, json_encode($quickP99Thresholds, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $quickP99Base = $quickPass;
            $quickP99Base['records'][] = ['benchmark' => 'bench_quick_p99', 'group' => 'g3', 'ops_per_sec' => 120, 'rtt_p99_ms' => 30.0, 'rounds' => 3, 'stdev_percent' => 10.0, 'quick' => true, 'mode' => 'quick', 'errors' => 0];
            $write('packages-latest.json', $quickP99Base);
            $this->assertSelfTest(
                'quick p99 override within quick threshold passes',
                $this->runSelfTestCommand($quickP99ThresholdsPath, $directory, 'packages-latest.json', false),
                0,
                ['FAIL' => 0],
            );
            $quickP99Base['records'][count($quickP99Base['records']) - 1]['rtt_p99_ms'] = 60.0;
            $write('packages-latest.json', $quickP99Base);
            $this->assertSelfTest(
                'quick p99 override above quick threshold fails',
                $this->runSelfTestCommand($quickP99ThresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['FAIL' => 1],
            );
            $quickP99Base['records'][count($quickP99Base['records']) - 1]['rtt_p99_ms'] = 30.0;
            $quickP99Base['records'][count($quickP99Base['records']) - 1]['stdev_percent'] = 45.0;
            $write('packages-latest.json', $quickP99Base);
            $this->assertSelfTest(
                'max_stdev_percent above limit fails',
                $this->runSelfTestCommand($quickP99ThresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['FAIL' => 1, 'WARN' => 1],
            );

            $tooFewRounds = $quickPass;
            $tooFewRounds['records'][0]['rounds'] = 2;
            $tooFewRounds['records'][0]['stdev_percent'] = 5.0;
            $tooFewRounds['records'][0]['mode'] = 'quick';
            $tooFewRounds['records'][0]['quick'] = true;
            $write('packages-latest.json', $tooFewRounds);
            $this->assertSelfTest(
                'record with fewer than 3 quick rounds fails',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['FAIL' => 2],
            );

            $fabricatedRounds = $quickPass;
            $fabricatedRounds['records'][0]['rounds'] = 3;
            $fabricatedRounds['records'][0]['stdev_percent'] = 0.0;
            $fabricatedRounds['records'][0]['synthetic_rounds'] = true;
            $fabricatedRounds['records'][0]['mode'] = 'quick';
            $fabricatedRounds['records'][0]['quick'] = true;
            $write('packages-latest.json', $fabricatedRounds);
            $this->assertSelfTest(
                'synthetic_rounds=true fabricated repeats fail methodology',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['FAIL' => 2],
            );

            $declaredSingleRun = $quickPass;
            $declaredSingleRun['records'][0]['rounds'] = 1;
            $declaredSingleRun['records'][0]['repeats'] = 1;
            $declaredSingleRun['records'][0]['repeatable'] = false;
            $declaredSingleRun['records'][0]['single_run'] = true;
            $declaredSingleRun['records'][0]['synthetic_rounds'] = false;
            $declaredSingleRun['records'][0]['stdev_percent'] = null;
            $declaredSingleRun['records'][0]['mode'] = 'quick';
            $declaredSingleRun['records'][0]['quick'] = true;
            $write('packages-latest.json', $declaredSingleRun);
            $this->assertSelfTest(
                'declared single-run is WARN, not fabricated repeated statistics',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                0,
                ['PASS' => 1, 'WARN' => 1, 'MISSING' => 2, 'FAIL' => 0],
            );

            $missingStdev = $quickPass;
            $missingStdev['records'][0]['rounds'] = 3;
            $missingStdev['records'][0]['mode'] = 'quick';
            $missingStdev['records'][0]['quick'] = true;
            $write('packages-latest.json', $missingStdev);
            $this->assertSelfTest(
                'rounds > 1 without stdev_percent fails methodology',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['FAIL' => 2],
            );

            $jitOff = $quickPass;
            $jitOff['environment'] = ['php_version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'zts' => false, 'opcache_jit' => 'tracing', 'opcache_jit_on' => false, 'run_id' => 'test', 'finished_at' => '2026-01-01T00:00:00+00:00'];
            $write('packages-latest.json', $jitOff);
            $jitResult = $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false);
            $this->assertSelfTest('JIT off fails methodology validation', $jitResult, 1, ['FAIL' => 1]);

            $noisy = $quickPass;
            $noisy['environment'] = ['php_version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'zts' => false, 'noisy' => true, 'load_per_cpu' => 0.75, 'noisy_reason' => 'load/cpu high', 'opcache_jit' => 'tracing', 'opcache_jit_on' => true];
            $noisy['run_id'] = 'test';
            $noisy['finished_at'] = '2026-01-01T00:00:00+00:00';
            $write('packages-latest.json', $noisy);
            $this->assertSelfTest('noisy host produces WARN not FAIL', $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false), 0, ['FAIL' => 0, 'WARN' => 2]);

            $cleanEnvironment = [
                'php_version' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'zts' => false,
                'opcache_jit' => 'tracing',
                'opcache_jit_on' => true,
                'noisy' => false,
                'load_per_cpu' => 0.1,
            ];
            $noisyEnvironment = $cleanEnvironment;
            $noisyEnvironment['noisy'] = true;
            $noisyEnvironment['load_per_cpu'] = 0.75;
            $noisyEnvironment['noisy_reason'] = 'load/cpu high';

            $cleanReport = [
                'config' => ['quick' => true, 'partial' => false],
                'records' => [
                    ['benchmark' => 'bench_a', 'group' => 'g1', 'ops_per_sec' => 75, 'errors' => 0, 'rounds' => 3, 'stdev_percent' => 5.0, 'mode' => 'quick', 'quick' => true],
                    ['benchmark' => 'bench_b', 'group' => 'g2', 'skipped' => true, 'reason' => 'service unavailable'],
                ],
                'failures' => [],
                'run_id' => 'test',
                'finished_at' => '2026-01-01T00:00:00+00:00',
            ];

            $noisyBelow = $cleanReport;
            $noisyBelow['environment'] = $noisyEnvironment;
            $noisyBelow['records'][0]['ops_per_sec'] = 25;
            $write('packages-latest.json', $noisyBelow);
            $noisyBelowResult = $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false);
            $this->assertSelfTest(
                'noisy report below quick threshold is WARN not FAIL',
                $noisyBelowResult,
                0,
                ['PASS' => 0, 'WARN' => 2, 'MISSING' => 2, 'FAIL' => 0],
            );
            $this->assertSelfTestCheck(
                'noisy report below quick threshold is WARN not FAIL',
                $noisyBelowResult,
                'bench_a',
                'WARN',
                'понижено до WARN: шумный хост',
            );
            $this->assertSelfTest(
                'fail-on-noisy keeps threshold violation as FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false, false, true),
                1,
                ['PASS' => 0, 'WARN' => 1, 'MISSING' => 2, 'FAIL' => 1],
            );

            $noisyHard = $noisyBelow;
            $noisyHard['records'][0]['errors'] = 5;
            $noisyHard['records'][0]['non_2xx'] = 2;
            $noisyHard['records'][0]['socket_errors'] = 'read 1';
            $write('packages-latest.json', $noisyHard);
            $noisyHardResult = $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false);
            $this->assertSelfTest(
                'noisy report keeps errors/non_2xx/socket_errors as FAIL',
                $noisyHardResult,
                1,
                ['FAIL' => 1],
            );
            $this->assertSelfTestCheck(
                'noisy report keeps errors/non_2xx/socket_errors as FAIL',
                $noisyHardResult,
                'bench_a',
                'FAIL',
                'errors 5 > 0',
            );

            $noisyMissingOps = $cleanReport;
            $noisyMissingOps['environment'] = $noisyEnvironment;
            unset($noisyMissingOps['records'][0]['ops_per_sec']);
            $write('packages-latest.json', $noisyMissingOps);
            $noisyMissingOpsResult = $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false);
            $this->assertSelfTest('noisy report keeps missing ops metric as FAIL', $noisyMissingOpsResult, 1, ['FAIL' => 1]);
            $this->assertSelfTestCheck(
                'noisy report keeps missing ops metric as FAIL',
                $noisyMissingOpsResult,
                'bench_a',
                'FAIL',
                'отсутствует метрика',
            );

            $noisyJit = $noisyBelow;
            $noisyJit['records'][0]['ops_per_sec'] = 75;
            $noisyJit['environment']['opcache_jit_on'] = false;
            $write('packages-latest.json', $noisyJit);
            $noisyJitResult = $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false);
            $this->assertSelfTest('noisy report keeps JIT-off methodology FAIL', $noisyJitResult, 1, ['FAIL' => 1]);
            $this->assertSelfTestCheck('noisy report keeps JIT-off methodology FAIL', $noisyJitResult, '__report_jit__', 'FAIL');

            $noisyRounds = $noisyBelow;
            $noisyRounds['records'][0]['ops_per_sec'] = 75;
            $noisyRounds['records'][0]['rounds'] = 2;
            $write('packages-latest.json', $noisyRounds);
            $this->assertSelfTest(
                'noisy report keeps insufficient rounds as FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                1,
                ['FAIL' => 2],
            );

            $noisyP99 = $cleanReport;
            $noisyP99['environment'] = $noisyEnvironment;
            $noisyP99['records'][] = ['benchmark' => 'bench_quick_p99', 'group' => 'g3', 'ops_per_sec' => 120, 'rtt_p99_ms' => 60.0, 'rounds' => 3, 'stdev_percent' => 45.0, 'mode' => 'quick', 'quick' => true, 'errors' => 0];
            $write('packages-latest.json', $noisyP99);
            $noisyP99Result = $this->runSelfTestCommand($quickP99ThresholdsPath, $directory, 'packages-latest.json', false);
            $this->assertSelfTest(
                'noisy report p99 and max_stdev violations downgrade to WARN',
                $noisyP99Result,
                0,
                ['PASS' => 1, 'WARN' => 3, 'MISSING' => 2, 'FAIL' => 0],
            );
            $this->assertSelfTestCheck(
                'noisy report p99 and max_stdev violations downgrade to WARN',
                $noisyP99Result,
                'bench_quick_p99',
                'WARN',
                'p99 60.0000 ms > 50.0000 ms',
            );

            $memoryThresholds = $thresholds;
            $memoryThresholds['reports']['packages-latest.json'][0]['max_memory_peak_bytes'] = 100;
            $memoryThresholdsPath = $directory . '/thresholds-memory.json';
            file_put_contents($memoryThresholdsPath, json_encode($memoryThresholds, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $noisyMemory = $noisyBelow;
            $noisyMemory['records'][0]['ops_per_sec'] = 75;
            $noisyMemory['records'][0]['peak_delta_bytes'] = 200;
            $write('packages-latest.json', $noisyMemory);
            $noisyMemoryResult = $this->runSelfTestCommand($memoryThresholdsPath, $directory, 'packages-latest.json', false);
            $this->assertSelfTest('noisy report keeps memory limit as FAIL', $noisyMemoryResult, 1, ['FAIL' => 1]);
            $this->assertSelfTestCheck(
                'noisy report keeps memory limit as FAIL',
                $noisyMemoryResult,
                'bench_a',
                'FAIL',
                'memory_peak_bytes 200 > 100',
            );

            $noisyByLoad = $noisyBelow;
            $noisyByLoad['environment'] = $cleanEnvironment;
            $noisyByLoad['environment']['load_per_cpu'] = 0.75;
            $write('packages-latest.json', $noisyByLoad);
            $noisyByLoadResult = $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false);
            $this->assertSelfTest(
                'load_per_cpu alone marks report noisy (noisy=false)',
                $noisyByLoadResult,
                0,
                ['PASS' => 0, 'WARN' => 2, 'MISSING' => 2, 'FAIL' => 0],
            );
            $this->assertSelfTestCheck(
                'load_per_cpu alone marks report noisy (noisy=false)',
                $noisyByLoadResult,
                'bench_a',
                'WARN',
                'понижено до WARN: шумный хост',
            );

            $write('packages-latest.json', $noisyP99);
            $strictP99Result = $this->runSelfTestCommand($quickP99ThresholdsPath, $directory, 'packages-latest.json', false, false, true);
            $this->assertSelfTest(
                'fail-on-noisy keeps p99 and max_stdev violations as FAIL',
                $strictP99Result,
                1,
                ['PASS' => 1, 'WARN' => 2, 'MISSING' => 2, 'FAIL' => 1],
            );
            $this->assertSelfTestCheck(
                'fail-on-noisy keeps p99 and max_stdev violations as FAIL',
                $strictP99Result,
                'bench_quick_p99',
                'FAIL',
                'p99 60.0000 ms > 50.0000 ms',
            );

            $normalStdevBelow = $cleanReport;
            $normalStdevBelow['environment'] = $cleanEnvironment;
            $normalStdevBelow['records'][0]['ops_per_sec'] = 40;
            $normalStdevBelow['records'][0]['stdev_percent'] = 45.0;
            $write('packages-latest.json', $normalStdevBelow);
            $normalStdevBelowResult = $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false);
            $this->assertSelfTest(
                'normal host keeps ops violation as FAIL despite high stdev',
                $normalStdevBelowResult,
                1,
                ['PASS' => 0, 'WARN' => 1, 'MISSING' => 2, 'FAIL' => 1],
            );
            $this->assertSelfTestCheck(
                'normal host keeps ops violation as FAIL despite high stdev',
                $normalStdevBelowResult,
                'bench_a',
                'FAIL',
                'ops/sec 40.00 ниже порога 50.00',
            );

            $missingQuick = $thresholds;
            unset($missingQuick['reports']['latest.json'][0]['quick_min_ops_per_sec']);
            $missingQuickPath = $directory . '/thresholds-missing-quick.json';
            file_put_contents($missingQuickPath, json_encode($missingQuick, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $missingQuickResult = $this->runSelfTestCommand($missingQuickPath, $directory, 'packages-latest.json', false);
            if ($missingQuickResult['exit'] !== 1) {
                throw new RuntimeException('threshold without quick_min_ops_per_sec must fail config validation');
            }

            $highStdev = $quickPass;
            $highStdev['records'][0]['rounds'] = 3;
            $highStdev['records'][0]['mode'] = 'quick';
            $highStdev['records'][0]['quick'] = true;
            $highStdev['records'][0]['stdev_percent'] = 30.0;
            $highStdev['environment'] = ['php_version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'zts' => false, 'opcache_jit' => 'tracing', 'opcache_jit_on' => true];
            $highStdev['run_id'] = 'test';
            $highStdev['finished_at'] = '2026-01-01T00:00:00+00:00';
            $write('packages-latest.json', $highStdev);
            $this->assertSelfTest(
                'high stdev produces WARN not FAIL',
                $this->runSelfTestCommand($thresholdsPath, $directory, 'packages-latest.json', false),
                0,
                ['FAIL' => 0, 'WARN' => 1],
            );

            $serviceThresholds = $thresholds;
            $serviceThresholds['reports']['packages-latest.json'][] = [
                'benchmark' => 'bench_service',
                'group' => 'redis_cache',
                'min_ops_per_sec' => 100,
                'quick_min_ops_per_sec' => 50,
                'allow_skipped' => true,
                'allow_missing' => true,
            ];
            $serviceThresholdsPath = $directory . '/thresholds-service.json';
            file_put_contents($serviceThresholdsPath, json_encode($serviceThresholds, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $serviceReport = $quickPass;
            $serviceReport['records'][] = ['benchmark' => 'bench_service', 'group' => 'redis_cache', 'skipped' => true, 'reason' => 'service unavailable'];
            $write('packages-latest.json', $serviceReport);
            $serviceAllowed = $this->runSelfTestCommand($serviceThresholdsPath, $directory, 'packages-latest.json', false);
            $this->assertSelfTest(
                'service skip allowed without --require-services',
                $serviceAllowed,
                0,
                ['FAIL' => 0, 'MISSING' => 3],
            );
            $serviceRequired = $this->runSelfTestCommand($serviceThresholdsPath, $directory, 'packages-latest.json', false, true);
            $this->assertSelfTest(
                'service skip fails with --require-services',
                $serviceRequired,
                1,
                ['FAIL' => 1],
            );

            $noisyServiceReport = $cleanReport;
            $noisyServiceReport['environment'] = $noisyEnvironment;
            $noisyServiceReport['records'][] = ['benchmark' => 'bench_service', 'group' => 'redis_cache', 'skipped' => true, 'reason' => 'service unavailable'];
            $write('packages-latest.json', $noisyServiceReport);
            $noisyServiceResult = $this->runSelfTestCommand($serviceThresholdsPath, $directory, 'packages-latest.json', false, true);
            $this->assertSelfTest('noisy report keeps required service skip as FAIL', $noisyServiceResult, 1, ['FAIL' => 1]);
            $this->assertSelfTestCheck(
                'noisy report keeps required service skip as FAIL',
                $noisyServiceResult,
                'bench_service',
                'FAIL',
                'skipped',
            );

            echo "check-thresholds self-test OK (report modes, mode params, warnings, non_2xx, socket_errors, wrk errors, http client metrics, partial, allow_missing/skipped, failures, degradation, p99, quick p99 override, max stdev, rounds, stdev, JIT, noisy downgrade/fail-on-noisy/hard checks, require-services, quick coverage)\n";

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
    private function runSelfTestCommand(string $thresholdsPath, string $directory, string $file, bool $quick, bool $requireServices = false, bool $failOnNoisy = false): array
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
        if ($requireServices) {
            $command[] = '--require-services';
        }
        if ($failOnNoisy) {
            $command[] = '--fail-on-noisy';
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

    private function assertSelfTestWarning(string $name, array $result, string $needle): void
    {
        $warnings = $result['json']['warnings'] ?? null;
        if (!is_array($warnings)) {
            throw new RuntimeException($name . ': JSON has no warnings');
        }

        foreach ($warnings as $warning) {
            if (is_string($warning) && str_contains($warning, $needle)) {
                return;
            }
        }

        throw new RuntimeException($name . ': expected warning containing ' . $needle);
    }

    private function assertSelfTestCheck(
        string $name,
        array $result,
        string $benchmark,
        string $expectedStatus,
        ?string $needle = null,
    ): void {
        $checks = $result['json']['checks'] ?? null;
        if (!is_array($checks)) {
            throw new RuntimeException($name . ': JSON has no checks');
        }
        foreach ($checks as $check) {
            if (!is_array($check) || ($check['benchmark'] ?? null) !== $benchmark) {
                continue;
            }
            $status = $check['status'] ?? null;
            if ($status !== $expectedStatus) {
                throw new RuntimeException(sprintf(
                    '%s: expected check %s status %s, got %s',
                    $name,
                    $benchmark,
                    $expectedStatus,
                    var_export($status, true),
                ));
            }
            if ($needle !== null && !str_contains((string) ($check['message'] ?? ''), $needle)) {
                throw new RuntimeException(sprintf(
                    '%s: check %s message does not contain %s (got: %s)',
                    $name,
                    $benchmark,
                    $needle,
                    (string) ($check['message'] ?? ''),
                ));
            }

            return;
        }

        throw new RuntimeException($name . ': check for ' . $benchmark . ' not found');
    }

    private function assertSelfTestValue(string $name, int|float $expected, mixed $actual): void
    {
        if ($actual !== $expected && (float) $actual !== (float) $expected) {
            throw new RuntimeException(sprintf(
                '%s: expected %s, got %s',
                $name,
                var_export($expected, true),
                var_export($actual, true),
            ));
        }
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
