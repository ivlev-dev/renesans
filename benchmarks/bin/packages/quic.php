<?php

declare(strict_types=1);

use Renesans\Benchmarks\PhpCommand;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$root = \dirname(__DIR__, 3);
$rounds = $quick ? 3 : 5;
$cases = ['quic', 'webtransport', 'quic-features'];
$command = PhpCommand::script($root . '/benchmarks/bin/run-micro.php', [
    ...$cases,
    '--rounds=' . $rounds,
]);
$descriptorSpec = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$process = \proc_open($command, $descriptorSpec, $pipes, $root);

if (!\is_resource($process)) {
    \fwrite(\STDERR, "Failed to start QUIC microbenchmark process\n");
    exit(1);
}

\fclose($pipes[0]);
$stdout = \stream_get_contents($pipes[1]);
$stderr = \stream_get_contents($pipes[2]);
\fclose($pipes[1]);
\fclose($pipes[2]);
$exit = \proc_close($process);

if ($stdout === false) {
    $stdout = '';
}

$records = 0;

foreach (\explode("\n", $stdout) as $line) {
    $line = \trim($line);

    if ($line === '' || $line[0] !== '{') {
        continue;
    }

    try {
        $decoded = \json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        continue;
    }

    if (!\is_array($decoded) || !isset($decoded['case'], $decoded['ops_per_sec'])) {
        continue;
    }

    $records++;
    $memoryPeak = isset($decoded['peak_mb']) ? (int) \round((float) $decoded['peak_mb'] * 1_048_576) : null;
    echo \json_encode([
        'benchmark' => (string) $decoded['case'],
        'package' => 'quic',
        'ops' => (int) ($decoded['iterations'] ?? 0) * \max(1, (int) ($decoded['rounds'] ?? 1)),
        'seconds' => isset($decoded['cpu_ms']) ? (float) $decoded['cpu_ms'] / 1000.0 : 0.0,
        'ops_per_sec' => (float) $decoded['ops_per_sec'],
        'ns_per_op' => (float) ($decoded['ns_per_op'] ?? 0.0),
        'memory_peak_bytes' => $memoryPeak,
    ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), \PHP_EOL;
}

if ($stderr !== false && \trim($stderr) !== '') {
    \fwrite(\STDERR, $stderr . \PHP_EOL);
}

exit($records > 0 && $exit === 0 ? 0 : 1);
