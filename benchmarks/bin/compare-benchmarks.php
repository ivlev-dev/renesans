#!/usr/bin/env php
<?php

declare(strict_types=1);

final class BenchmarkComparator
{
    private const REPORTS = [
        'latest.json',
        'servers-latest.json',
        'http-client-latest.json',
        'http2-latest.json',
        'http-features-latest.json',
        'packages-latest.json',
        'extended-latest.json',
    ];

    public function run(array $argv): int
    {
        $options = $this->parseOptions($argv);

        if ($options['help']) {
            fwrite(STDOUT, $this->usage() . PHP_EOL);

            return 0;
        }

        if ($options['selfTest']) {
            return $this->selfTest();
        }

        $baselineDir = $options['baseline'];
        $currentDir = $options['current'];
        $availableBaseline = $this->availableReports($baselineDir);

        if ($availableBaseline === []) {
            $message = 'baseline report not found in ' . $baselineDir . '; comparison skipped';
            if ($options['json']) {
                fwrite(STDOUT, json_encode([
                    'status' => 'SKIPPED',
                    'message' => $message,
                    'summary' => ['PASS' => 0, 'WARN' => 0, 'FAIL' => 0, 'SKIPPED' => 1],
                    'comparisons' => [],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
            } else {
                fwrite(STDOUT, $message . PHP_EOL);
            }

            if ($options['output'] !== null) {
                $this->writeOutput($options['output'], [
                    'status' => 'SKIPPED',
                    'message' => $message,
                    'summary' => ['PASS' => 0, 'WARN' => 0, 'FAIL' => 0, 'SKIPPED' => 1],
                    'comparisons' => [],
                ]);
            }

            return 0;
        }

        $comparisons = [];
        $reports = [];

        foreach ($availableBaseline as $file) {
            $baselinePath = $baselineDir . '/' . $file;
            $currentPath = $currentDir . '/' . $file;

            if (!is_file($currentPath)) {
                $reports[$file] = ['status' => 'SKIPPED', 'reason' => 'current report missing'];
                continue;
            }

            $baseline = $this->loadReport($baselinePath);
            $current = $this->loadReport($currentPath);
            $noisy = ($current['environment']['noisy'] ?? false) === true
                || ($current['environment']['load_per_cpu'] ?? 0.0) >= 0.3;

            if (isset($baseline['config']['mode'], $current['config']['mode']) && $baseline['config']['mode'] !== $current['config']['mode']) {
                $comparisons[] = [
                    'file' => $file,
                    'benchmark' => '__report_mode__',
                    'status' => 'WARN',
                    'message' => sprintf('baseline mode=%s, current mode=%s', (string) $baseline['config']['mode'], (string) $current['config']['mode']),
                ];
            }

            $baselineRecords = $this->indexRecords($baseline);
            $currentRecords = $this->indexRecords($current);
            $count = 0;

            foreach ($currentRecords as $key => $currentRecord) {
                if (!isset($baselineRecords[$key])) {
                    continue;
                }

                $count++;
                $baselineRecord = $baselineRecords[$key];
                $comparisons[] = $this->compareRecord(
                    $file,
                    $currentRecord,
                    $baselineRecord,
                    $noisy,
                    $options,
                );
            }

            $reports[$file] = [
                'status' => $count > 0 ? 'COMPARED' : 'SKIPPED',
                'compared' => $count,
                'noisy' => $noisy,
            ];
        }

        $summary = ['PASS' => 0, 'WARN' => 0, 'FAIL' => 0, 'SKIPPED' => 0];
        foreach ($comparisons as $comparison) {
            $status = $comparison['status'];
            if (isset($summary[$status])) {
                $summary[$status]++;
            }
        }
        if ($comparisons === []) {
            $summary['SKIPPED']++;
        }

        $exit = $summary['FAIL'] > 0 ? 1 : 0;
        $payload = [
            'status' => $summary['FAIL'] > 0 ? 'FAIL' : ($summary['WARN'] > 0 ? 'WARN' : ($summary['PASS'] > 0 ? 'PASS' : 'SKIPPED')),
            'baseline_dir' => $baselineDir,
            'current_dir' => $currentDir,
            'config' => [
                'degradation_percent' => $options['degradation'],
                'p99_regression_percent' => $options['p99'],
                'cv_max_percent' => $options['cvMax'],
                'fail_on_noisy' => $options['failOnNoisy'],
            ],
            'reports' => $reports,
            'summary' => $summary,
            'comparisons' => $comparisons,
        ];

        if ($options['json']) {
            fwrite(STDOUT, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
        } else {
            fwrite(STDOUT, 'Baseline comparison' . PHP_EOL);
            fwrite(STDOUT, sprintf(
                'Опоры: baseline=%s current=%s degradation>%.1f%% p99>+%.1f%% cv>%.1f%% fail_on_noisy=%s',
                $baselineDir,
                $currentDir,
                $options['degradation'],
                $options['p99'],
                $options['cvMax'],
                $options['failOnNoisy'] ? 'yes' : 'no',
            ) . PHP_EOL);
            foreach ($comparisons as $comparison) {
                $target = (string) $comparison['benchmark'];
                if (isset($comparison['runtime']) && $comparison['runtime'] !== null) {
                    $target .= ' [' . $comparison['runtime'] . ']';
                }
                if (isset($comparison['group']) && $comparison['group'] !== null) {
                    $target .= ' [' . $comparison['group'] . ']';
                }
                fwrite(STDOUT, sprintf(
                    '[%s] %s :: %s — %s%s',
                    $comparison['status'],
                    $comparison['file'],
                    $target,
                    $comparison['message'],
                    PHP_EOL,
                ));
            }
            fwrite(STDOUT, sprintf(
                'Итого: PASS=%d WARN=%d FAIL=%d SKIPPED=%d',
                $summary['PASS'],
                $summary['WARN'],
                $summary['FAIL'],
                $summary['SKIPPED'],
            ) . PHP_EOL);
        }

        if ($options['output'] !== null) {
            $this->writeOutput($options['output'], $payload);
        }

        return $exit;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseOptions(array $argv): array
    {
        $options = [
            'baseline' => dirname(__DIR__) . '/baseline',
            'current' => dirname(__DIR__) . '/results',
            'degradation' => 30.0,
            'p99' => 100.0,
            'cvMax' => 50.0,
            'failOnNoisy' => false,
            'json' => false,
            'help' => false,
            'selfTest' => false,
            'output' => null,
        ];

        foreach (array_slice($argv, 1) as $argument) {
            if (!is_string($argument)) {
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
            if ($argument === '--fail-on-noisy') {
                $options['failOnNoisy'] = true;
                continue;
            }
            if (str_starts_with($argument, '--baseline=')) {
                $options['baseline'] = substr($argument, 11);
                continue;
            }
            if (str_starts_with($argument, '--current=')) {
                $options['current'] = substr($argument, 10);
                continue;
            }
            if (str_starts_with($argument, '--degradation-percent=')) {
                $options['degradation'] = (float) substr($argument, 22);
                continue;
            }
            if (str_starts_with($argument, '--p99-regression-percent=')) {
                $options['p99'] = (float) substr($argument, 25);
                continue;
            }
            if (str_starts_with($argument, '--cv-max-percent=')) {
                $options['cvMax'] = (float) substr($argument, 17);
                continue;
            }
            if (str_starts_with($argument, '--output=')) {
                $options['output'] = substr($argument, 9);
                continue;
            }

            throw new InvalidArgumentException('Unknown option: ' . $argument);
        }

        if ($options['degradation'] < 0.0 || $options['p99'] < 0.0 || $options['cvMax'] < 0.0) {
            throw new InvalidArgumentException('Comparison percentages must be non-negative');
        }

        return $options;
    }

    private function usage(): string
    {
        return <<<'TXT'
        Usage: php bin/compare-benchmarks.php [options]

          --baseline=DIR                 baseline reports (default benchmarks/baseline)
          --current=DIR                  current reports (default benchmarks/results)
          --degradation-percent=30       max allowed median ops/sec drop, %
          --p99-regression-percent=100   max allowed p99 increase over baseline, %
          --cv-max-percent=50            max allowed CV (stdev_percent), %
          --fail-on-noisy                treat noisy current reports as FAIL instead of WARN
          --output=FILE                  write JSON comparison report
          --json                         print JSON to stdout
          --self-test                    compare helper self-test
          --help, -h                     show help

        Compares median ops/sec, p99 and CV/stdev по одинаковым benchmark/runtime/group.
        Missing baseline returns SKIPPED exit 0. Noisy current report turns violations into WARN
        unless --fail-on-noisy is set. Exit 1 only when at least one FAIL exists.
        TXT;
    }

    /**
     * @return list<string>
     */
    private function availableReports(string $directory): array
    {
        $available = [];
        foreach (self::REPORTS as $report) {
            if (is_file($directory . '/' . $report)) {
                $available[] = $report;
            }
        }

        return $available;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadReport(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read report: ' . $path);
        }

        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Report must be a JSON object: ' . $path);
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, array<string, mixed>>
     */
    private function indexRecords(array $report): array
    {
        $records = [];
        $raw = $report['records'] ?? $report['results'] ?? [];
        if (!is_array($raw)) {
            return $records;
        }

        foreach ($raw as $record) {
            if (!is_array($record) || ($record['skipped'] ?? false) === true) {
                continue;
            }

            $benchmark = $record['benchmark'] ?? null;
            if (!is_string($benchmark) || $benchmark === '') {
                continue;
            }

            $runtime = is_string($record['runtime'] ?? null) ? $record['runtime'] : '';
            $group = is_string($record['group'] ?? null) ? $record['group'] : '';
            $key = $group . '|' . $runtime . '|' . $benchmark;
            $records[$key] = $record;
        }

        return $records;
    }

    private function ops(array $record): ?float
    {
        foreach (['ops_per_sec', 'requests_per_sec', 'messages_per_sec'] as $field) {
            if (isset($record[$field]) && is_numeric($record[$field])) {
                return (float) $record[$field];
            }
        }

        return null;
    }

    private function p99(array $record): ?float
    {
        foreach (['rtt_p99_ms', 'latency_p99_ms', 'p99_ms'] as $field) {
            if (isset($record[$field]) && is_numeric($record[$field])) {
                return (float) $record[$field];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function compareRecord(
        string $file,
        array $current,
        array $baseline,
        bool $noisy,
        array $options,
    ): array {
        $benchmark = (string) ($current['benchmark'] ?? '');
        $runtime = is_string($current['runtime'] ?? null) ? $current['runtime'] : null;
        $group = is_string($current['group'] ?? null) ? $current['group'] : null;
        $violations = [];
        $warnings = [];

        $currentOps = $this->ops($current);
        $baselineOps = $this->ops($baseline);
        $opsDelta = null;

        if ($currentOps === null || $baselineOps === null || $baselineOps <= 0.0) {
            $warnings[] = 'median ops/sec недоступен для сравнения';
        } else {
            $opsDelta = ($currentOps - $baselineOps) / $baselineOps * 100.0;
            if ($opsDelta < -$options['degradation']) {
                $violations[] = sprintf(
                    'median ops/sec %.2f -> %.2f (%.1f%%, порог -%.1f%%)',
                    $baselineOps,
                    $currentOps,
                    $opsDelta,
                    $options['degradation'],
                );
            }
        }

        $currentP99 = $this->p99($current);
        $baselineP99 = $this->p99($baseline);
        $p99Delta = null;

        if ($currentP99 !== null && $baselineP99 !== null && $baselineP99 > 0.0) {
            $p99Delta = ($currentP99 - $baselineP99) / $baselineP99 * 100.0;
            if ($p99Delta > $options['p99']) {
                $violations[] = sprintf(
                    'p99 %.4f -> %.4f ms (+%.1f%%, порог +%.1f%%)',
                    $baselineP99,
                    $currentP99,
                    $p99Delta,
                    $options['p99'],
                );
            }
        }

        $currentCv = isset($current['stdev_percent']) && is_numeric($current['stdev_percent']) ? (float) $current['stdev_percent'] : null;
        $baselineCv = isset($baseline['stdev_percent']) && is_numeric($baseline['stdev_percent']) ? (float) $baseline['stdev_percent'] : null;

        if ($currentCv !== null && $currentCv > $options['cvMax']) {
            $warnings[] = sprintf('CV/stdev %.1f%% > %.1f%%', $currentCv, $options['cvMax']);
        }

        $status = 'PASS';
        $messages = [];

        if ($violations !== []) {
            $messages = $violations;
            if ($noisy && !$options['failOnNoisy']) {
                $status = 'WARN';
                $messages[] = 'отчёт снят на шумном хосте (noisy=true), деградация понижена до WARN';
            } else {
                $status = 'FAIL';
            }
        } elseif ($warnings !== []) {
            $status = 'WARN';
            $messages = $warnings;
        } else {
            $messages[] = sprintf(
                'ops %+.1f%%, p99 %s, CV %s',
                $opsDelta ?? 0.0,
                $p99Delta === null ? 'n/a' : sprintf('%+.1f%%', $p99Delta),
                $currentCv === null ? 'n/a' : sprintf('%.1f%%', $currentCv),
            );
        }

        return [
            'file' => $file,
            'benchmark' => $benchmark,
            'runtime' => $runtime,
            'group' => $group,
            'status' => $status,
            'message' => implode('; ', $messages),
            'median_ops_per_sec' => [
                'baseline' => $baselineOps,
                'current' => $currentOps,
                'delta_percent' => $opsDelta === null ? null : round($opsDelta, 2),
            ],
            'p99_ms' => [
                'baseline' => $baselineP99,
                'current' => $currentP99,
                'delta_percent' => $p99Delta === null ? null : round($p99Delta, 2),
            ],
            'stdev_percent' => [
                'baseline' => $baselineCv,
                'current' => $currentCv,
            ],
            'noisy' => $noisy,
        ];
    }

    private function writeOutput(string $path, array $payload): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create comparison output directory: ' . $directory);
        }

        file_put_contents(
            $path,
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL,
        );
    }

    private function selfTest(): int
    {
        $baseline = [
            'config' => ['mode' => 'full'],
            'environment' => ['noisy' => false],
            'records' => [
                ['benchmark' => 'bench_a', 'runtime' => 'rt', 'ops_per_sec' => 100.0, 'rtt_p99_ms' => 10.0, 'stdev_percent' => 5.0],
                ['benchmark' => 'bench_b', 'runtime' => 'rt', 'ops_per_sec' => 100.0, 'stdev_percent' => 5.0],
            ],
        ];
        $current = [
            'config' => ['mode' => 'full'],
            'environment' => ['noisy' => false],
            'records' => [
                ['benchmark' => 'bench_a', 'runtime' => 'rt', 'ops_per_sec' => 60.0, 'rtt_p99_ms' => 30.0, 'stdev_percent' => 5.0],
                ['benchmark' => 'bench_b', 'runtime' => 'rt', 'ops_per_sec' => 90.0, 'stdev_percent' => 60.0],
            ],
        ];

        $options = [
            'degradation' => 30.0,
            'p99' => 100.0,
            'cvMax' => 50.0,
            'failOnNoisy' => false,
        ];
        $a = $this->compareRecord('x.json', $current['records'][0], $baseline['records'][0], false, $options);
        $b = $this->compareRecord('x.json', $current['records'][1], $baseline['records'][1], false, $options);
        if ($a['status'] !== 'FAIL' || $b['status'] !== 'WARN') {
            fwrite(STDERR, 'compare self-test failed: unexpected statuses ' . $a['status'] . '/' . $b['status'] . PHP_EOL);

            return 1;
        }

        $noisy = $this->compareRecord('x.json', $current['records'][0], $baseline['records'][0], true, $options);
        if ($noisy['status'] !== 'WARN') {
            fwrite(STDERR, 'compare self-test failed: noisy must downgrade FAIL to WARN' . PHP_EOL);

            return 1;
        }

        $strictNoisy = $options;
        $strictNoisy['failOnNoisy'] = true;
        $strict = $this->compareRecord('x.json', $current['records'][0], $baseline['records'][0], true, $strictNoisy);
        if ($strict['status'] !== 'FAIL') {
            fwrite(STDERR, 'compare self-test failed: fail-on-noisy must keep FAIL' . PHP_EOL);

            return 1;
        }

        echo "compare-benchmarks self-test OK (degradation, p99, CV/stdev, noisy)\n";

        return 0;
    }
}

try {
    $comparator = new BenchmarkComparator();
    exit($comparator->run($_SERVER['argv'] ?? []));
} catch (Throwable $exception) {
    fwrite(STDERR, 'compare-benchmarks error: ' . $exception->getMessage() . PHP_EOL);
    exit(2);
}
