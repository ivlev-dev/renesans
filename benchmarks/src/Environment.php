<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class Environment
{
    private const DEFAULT_LOAD_THRESHOLD = 0.3;

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    public static function loadAverages(): array
    {
        $load = sys_getloadavg();

        if (!is_array($load)) {
            return [0.0, 0.0, 0.0];
        }

        return [(float) $load[0], (float) $load[1], (float) $load[2]];
    }

    public static function cpuCount(): int
    {
        $count = 0;
        $nproc = @shell_exec('nproc 2>/dev/null');

        if (is_string($nproc) && ctype_digit(trim($nproc))) {
            $count = (int) trim($nproc);
        }

        if ($count < 1 && is_readable('/proc/cpuinfo')) {
            $contents = @file_get_contents('/proc/cpuinfo');

            if (is_string($contents)) {
                $count = preg_match_all('/^processor\s*:/m', $contents);
            }
        }

        return max(1, $count);
    }

    public static function cpuModel(): ?string
    {
        if (!is_readable('/proc/cpuinfo')) {
            return null;
        }

        $contents = @file_get_contents('/proc/cpuinfo');

        if (!is_string($contents)) {
            return null;
        }

        if (preg_match('/^model name\s*:\s*(.+)$/m', $contents, $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }

    public static function loadPerCpu(?float $load1 = null): float
    {
        $load1 ??= self::loadAverages()[0];

        return $load1 / self::cpuCount();
    }

    public static function loadThreshold(): float
    {
        $configured = getenv('BENCH_MAX_LOAD_PER_CPU');

        if (is_string($configured) && is_numeric($configured)) {
            return (float) $configured;
        }

        return self::DEFAULT_LOAD_THRESHOLD;
    }

    public static function isNoisy(?float $load1 = null): bool
    {
        return self::loadPerCpu($load1) >= self::loadThreshold();
    }

    public static function requireQuiet(bool $requireQuiet, string $runner): bool
    {
        $load = self::loadAverages()[0];
        $perCpu = self::loadPerCpu($load);

        if ($perCpu < self::loadThreshold()) {
            return false;
        }

        fwrite(STDERR, sprintf(
            "[%s] WARNING: noisy host load_average/cpu_count=%.3f (load1=%.2f, cpus=%d, threshold=%.2f); report marked noisy\n",
            $runner,
            $perCpu,
            $load,
            self::cpuCount(),
            self::loadThreshold(),
        ));

        return $requireQuiet;
    }

    /**
     * @return array<string, mixed>
     */
    public static function opcacheActual(): array
    {
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $jit = is_array($status) && isset($status['jit']) && is_array($status['jit']) ? $status['jit'] : [];
        $enabled = is_array($status) ? (bool) ($status['opcache_enabled'] ?? false) : false;

        return [
            'enabled' => $enabled,
            'enable_cli' => ini_get('opcache.enable_cli'),
            'jit' => ini_get('opcache.jit'),
            'jit_buffer_size' => ini_get('opcache.jit_buffer_size'),
            'jit_on' => (bool) ($jit['on'] ?? $jit['enabled'] ?? false),
            'jit_kind' => $jit['kind'] ?? null,
            'jit_buffer_actual_bytes' => $jit['buffer_size'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function competitorVersions(): array
    {
        $installed = [];
        if (class_exists(\Composer\InstalledVersions::class)) {
            foreach ([
                'revolt/event-loop',
                'workerman/workerman',
                'workerman/coroutine',
                'amphp/http-server',
                'amphp/websocket-server',
                'amphp/socket',
                'react/http',
                'react/socket',
                'react/event-loop',
                'spiral/roadrunner-http',
                'spiral/roadrunner-worker',
                'nyholm/psr7',
                'renesans/event-loop',
                'renesans/coroutine',
            ] as $package) {
                if (\Composer\InstalledVersions::isInstalled($package)) {
                    $installed[$package] = \Composer\InstalledVersions::getPrettyVersion($package);
                }
            }
        }

        return [
            'php' => PHP_VERSION,
            'openswoole' => phpversion('openswoole') ?: null,
            'revolt' => $installed['revolt/event-loop'] ?? null,
            'workerman' => $installed['workerman/workerman'] ?? null,
            'amphp' => $installed['amphp/http-server'] ?? null,
            'reactphp' => $installed['react/http'] ?? null,
            'roadrunner' => self::binaryVersion(Runtime::roadRunnerBinary(), ['--version', 'version']),
            'frankenphp' => self::binaryVersion(Runtime::frankenPhpBinary(), ['version']),
            'wrk' => trim((string) @shell_exec('wrk --version 2>&1 | head -1')),
            'packages' => $installed,
        ];
    }

    /**
     * @param list<string> $arguments
     */
    private static function binaryVersion(string $binary, array $arguments): ?string
    {
        if (!is_executable($binary)) {
            return null;
        }

        foreach ($arguments as $argument) {
            $output = @shell_exec(escapeshellarg($binary) . ' ' . $argument . ' 2>&1 | head -1');

            if (is_string($output) && trim($output) !== '') {
                return trim($output);
            }
        }

        return null;
    }

    public static function gitCommit(): ?string
    {
        $root = dirname(__DIR__, 2);
        $commit = @shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse HEAD 2>/dev/null');

        return is_string($commit) && trim($commit) !== '' ? trim($commit) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function capture(): array
    {
        $load = self::loadAverages();
        $opcache = self::opcacheActual();
        $cpuCount = self::cpuCount();
        $noisy = self::isNoisy($load[0]);

        return [
            'php_version' => PHP_VERSION,
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'zts' => (bool) PHP_ZTS,
            'cpu_count' => $cpuCount,
            'cpu_model' => self::cpuModel(),
            'kernel' => php_uname('r'),
            'host' => gethostname() ?: null,
            'load_average' => $load[0],
            'load_average_1' => $load[0],
            'load_average_5' => $load[1],
            'load_average_15' => $load[2],
            'load_per_cpu' => round(self::loadPerCpu($load[0]), 4),
            'noisy' => $noisy,
            'noisy_threshold_load_per_cpu' => self::loadThreshold(),
            'opcache' => $opcache,
            'opcache_enable_cli' => $opcache['enable_cli'],
            'opcache_jit' => $opcache['jit'],
            'opcache_jit_on' => $opcache['jit_on'],
            'opcache_jit_buffer_size' => $opcache['jit_buffer_size'],
            'php_flags' => PhpCommand::flags(),
            'memory_limit' => ini_get('memory_limit'),
            'php_ini_loaded_file' => php_ini_loaded_file() ?: null,
            'competitors' => self::competitorVersions(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function childOpcacheActual(): array
    {
        $code = '$s = function_exists("opcache_get_status") ? opcache_get_status(false) : false; $jit = is_array($s) && isset($s["jit"]) && is_array($s["jit"]) ? $s["jit"] : []; echo json_encode(["enabled" => is_array($s) ? (bool) ($s["opcache_enabled"] ?? false) : false, "enable_cli" => ini_get("opcache.enable_cli"), "jit" => ini_get("opcache.jit"), "jit_buffer_size" => ini_get("opcache.jit_buffer_size"), "jit_on" => (bool) ($jit["on"] ?? $jit["enabled"] ?? false), "jit_kind" => $jit["kind"] ?? null, "jit_buffer_actual_bytes" => $jit["buffer_size"] ?? null]);';
        $command = array_merge([PHP_BINARY], PhpCommand::flags(), ['-r', $code]);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($command, $descriptors, $pipes);

        if (is_resource($process)) {
            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $decoded = json_decode(trim($stdout), true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $jit = PhpCommand::effectiveIni('opcache.jit');

        return [
            'enabled' => PhpCommand::effectiveIni('opcache.enable_cli') === '1',
            'enable_cli' => PhpCommand::effectiveIni('opcache.enable_cli'),
            'jit' => $jit,
            'jit_buffer_size' => PhpCommand::effectiveIni('opcache.jit_buffer_size'),
            'jit_on' => is_string($jit) && !in_array(strtolower($jit), ['disable', 'off', '0', ''], true),
            'jit_kind' => null,
            'jit_buffer_actual_bytes' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function childProcessProfile(): array
    {
        $capture = self::capture();
        $childOpcache = self::childOpcacheActual();

        return [
            'php_version' => PHP_VERSION,
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'zts' => (bool) PHP_ZTS,
            'cpu_count' => $capture['cpu_count'],
            'cpu_model' => $capture['cpu_model'],
            'kernel' => $capture['kernel'],
            'host' => $capture['host'],
            'load_average' => $capture['load_average'],
            'load_average_1' => $capture['load_average_1'],
            'load_average_5' => $capture['load_average_5'],
            'load_average_15' => $capture['load_average_15'],
            'load_per_cpu' => $capture['load_per_cpu'],
            'noisy' => $capture['noisy'],
            'noisy_threshold_load_per_cpu' => $capture['noisy_threshold_load_per_cpu'],
            'php_flags' => PhpCommand::flags(),
            'memory_limit' => PhpCommand::effectiveIni('memory_limit'),
            'opcache_enable_cli' => $childOpcache['enable_cli'] ?? PhpCommand::effectiveIni('opcache.enable_cli'),
            'opcache_jit' => $childOpcache['jit'] ?? PhpCommand::effectiveIni('opcache.jit'),
            'opcache_jit_on' => (bool) ($childOpcache['jit_on'] ?? false),
            'opcache_jit_buffer_size' => $childOpcache['jit_buffer_size'] ?? PhpCommand::effectiveIni('opcache.jit_buffer_size'),
            'opcache' => $childOpcache,
            'competitors' => $capture['competitors'],
        ];
    }

    /**
     * @param array<string, mixed> $environment
     * @return array<string, mixed>
     */
    public static function withLoadWindow(array $environment, float $loadStart, float $loadEnd): array
    {
        $cpuCount = max(1, (int) ($environment['cpu_count'] ?? self::cpuCount()));
        $envNoisy = (bool) ($environment['noisy'] ?? false);
        $loadEndPerCpu = $loadEnd / $cpuCount;
        $loadStartPerCpu = $loadStart / $cpuCount;
        $threshold = (float) ($environment['noisy_threshold_load_per_cpu'] ?? self::loadThreshold());

        $environment['load_average'] = $loadStart;
        $environment['load_average_start'] = $loadStart;
        $environment['load_average_end'] = $loadEnd;
        $environment['load_average_end_1'] = $loadEnd;
        $environment['load_per_cpu'] = round(max($loadStartPerCpu, $loadEndPerCpu), 4);
        $environment['noisy'] = $envNoisy || max($loadStartPerCpu, $loadEndPerCpu) >= $threshold;
        if ($environment['noisy']) {
            $environment['noisy_reason'] = sprintf(
                'load/cpu start=%.3f end=%.3f threshold=%.3f',
                $loadStartPerCpu,
                $loadEndPerCpu,
                $threshold,
            );
        }

        return $environment;
    }
}
