<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

use RuntimeException;

final class Report
{
    public static function runId(): string
    {
        return date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public static function finalize(
        array $report,
        string $startedAt,
        float $startTime,
        bool $quick,
        ?string $mode = null,
        ?float $loadStart = null,
        ?string $runId = null,
    ): array {
        $resolvedMode = $mode ?? ($quick ? 'quick' : 'full');
        $loadStart ??= Environment::loadAverages()[0];
        $loadEnd = Environment::loadAverages()[0];

        $config = is_array($report['config'] ?? null) ? $report['config'] : [];
        $config['quick'] = $quick;
        $config['mode'] = $resolvedMode;

        $environment = is_array($report['environment'] ?? null) ? $report['environment'] : [];
        if (!isset($environment['php_version'])) {
            $environment = array_merge(Environment::capture(), $environment);
        }
        $environment = Environment::withLoadWindow($environment, $loadStart, $loadEnd);

        $report['started_at'] = $report['started_at'] ?? $startedAt;
        $report['finished_at'] = date(DATE_ATOM);
        $report['config'] = $config;
        $report['environment'] = $environment;
        $report['mode'] = $resolvedMode;
        $report['run_id'] = $report['run_id'] ?? $runId ?? self::runId();
        $report['git_commit'] = $report['git_commit'] ?? Environment::gitCommit();
        $report['host'] = $report['host'] ?? ($environment['host'] ?? (gethostname() ?: null));
        $report['elapsed_seconds'] = $report['elapsed_seconds'] ?? round(microtime(true) - $startTime, 3);

        return $report;
    }

    public static function atomicWrite(string $path, string $contents): void
    {
        $directory = dirname($path);

        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create results directory: ' . $directory);
        }

        $temp = tempnam($directory, '.report-');

        if ($temp === false) {
            throw new RuntimeException('Cannot create temporary report file in ' . $directory);
        }

        try {
            if (file_put_contents($temp, $contents) === false) {
                throw new RuntimeException('Cannot write temporary report file: ' . $temp);
            }
            @chmod($temp, 0664);

            if (!@rename($temp, $path)) {
                throw new RuntimeException('Cannot rename report file to ' . $path);
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * @param array<string, mixed> $report
     */
    public static function save(
        string $resultsDir,
        string $latestFile,
        string $runFilePrefix,
        array $report,
    ): string {
        if (!is_dir($resultsDir) && !mkdir($resultsDir, 0775, true) && !is_dir($resultsDir)) {
            throw new RuntimeException('Cannot create results directory: ' . $resultsDir);
        }

        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
        $lockPath = $resultsDir . '/.bench.lock';
        $lock = fopen($lockPath, 'c');

        if ($lock === false) {
            throw new RuntimeException('Cannot open benchmark lock: ' . $lockPath);
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot acquire benchmark lock: ' . $lockPath);
            }

            $runId = is_string($report['run_id'] ?? null) ? $report['run_id'] : self::runId();
            $runFile = in_array($runFilePrefix, ['run', 'servers'], true)
                ? $runFilePrefix . '-' . $runId . '.json'
                : $runFilePrefix . '-run-' . $runId . '.json';
            self::atomicWrite($resultsDir . '/' . $runFile, $json);
            self::atomicWrite($resultsDir . '/' . $latestFile, $json);
            self::atomicWrite($resultsDir . '/' . $runFilePrefix . '-latest.manifest.json', json_encode([
                'latest_file' => $latestFile,
                'run_file' => $runFile,
                'run_id' => $runId,
                'git_commit' => $report['git_commit'] ?? null,
                'mode' => $report['mode'] ?? null,
                'finished_at' => $report['finished_at'] ?? null,
                'host' => $report['host'] ?? null,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);

            return $runFile;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
