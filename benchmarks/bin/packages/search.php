<?php

declare(strict_types=1);

use Renesans\Http\Client\HttpClientOptions;
use Renesans\Manticore\ManticoreClient;
use Renesans\Qdrant\QdrantClient;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

function emitSearchBenchmark(array $record): void
{
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}

function emitSearchResult(
    string $benchmark,
    string $package,
    int $ops,
    float $seconds,
    ?float $rttAvgMs,
    ?float $rttP99Ms,
    string $notes,
): void {
    $last = is_array($GLOBALS['searchLastResult'] ?? null) ? $GLOBALS['searchLastResult'] : [];
    $roundSeconds = is_array($last['round_seconds'] ?? null) ? $last['round_seconds'] : [$seconds];
    $rounds = max(1, count($roundSeconds));
    $roundOpsPerSec = [];
    foreach ($roundSeconds as $roundSecond) {
        $roundOpsPerSec[] = $roundSecond > 0.0 ? $ops / $roundSecond : 0.0;
    }
    $totalSeconds = array_sum(array_map(static fn (mixed $value): float => (float) $value, $roundSeconds));
    $summary = \Renesans\Benchmarks\Stats::summary($roundOpsPerSec);
    $totalOps = $ops * $rounds;
    $latencies = is_array($last['latencies_ms'] ?? null) ? $last['latencies_ms'] : [];
    $latency = \Renesans\Benchmarks\BenchmarkRunner::latencySummary(array_map(static fn (mixed $value): float => (float) $value, $latencies));
    $mode = !empty($GLOBALS['benchQuick']) ? 'quick' : 'full';

    emitSearchBenchmark([
        'benchmark' => $benchmark,
        'package' => $package,
        'ops' => $totalOps,
        'seconds' => round($totalSeconds, 6),
        'ops_per_sec' => round($summary['median'], 2),
        'rtt_avg_ms' => $rttAvgMs ?? $latency['rtt_avg_ms'],
        'rtt_p99_ms' => $rttP99Ms ?? $latency['rtt_p99_ms'],
        'memory_peak_bytes' => memory_get_peak_usage(true),
        'notes' => $notes,
        'rounds' => $rounds,
        'repeats' => $rounds,
        'stdev_percent' => round($summary['stdev_percent'], 3),
        'min_ops_per_sec' => round($summary['min'], 2),
        'max_ops_per_sec' => round($summary['max'], 2),
        'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 2), $roundOpsPerSec),
        'warmup_iterations' => (int) ($last['warmup_iterations'] ?? 0),
        'warmup_seconds' => (float) ($last['warmup_seconds'] ?? 0.0),
        'mode' => $mode,
        'quick' => $mode === 'quick',
    ]);
}

function emitSearchSkipped(string $benchmark, string $package, string $reason): void
{
    emitSearchBenchmark([
        'benchmark' => $benchmark,
        'package' => $package,
        'ops' => 0,
        'seconds' => 0.0,
        'ops_per_sec' => 0.0,
        'rtt_avg_ms' => null,
        'rtt_p99_ms' => null,
        'memory_peak_bytes' => null,
        'notes' => 'skipped',
        'skipped' => true,
        'reason' => $reason,
    ]);
}

function measureSearchLoop(int $iterations, callable $operation, bool $warmup = true): array
{
    $quick = !empty($GLOBALS['benchQuick']);
    $mode = $quick ? 'quick' : 'full';
    $rounds = \Renesans\Benchmarks\BenchmarkRunner::roundsForMode($mode);
    $warmupIterations = 0;
    $warmupSeconds = 0.0;

    if ($warmup && $iterations > 0) {
        $warmupStarted = hrtime(true);
        $operation(0);
        $warmupIterations = 1;
        $warmupSeconds = (hrtime(true) - $warmupStarted) / 1_000_000_000;
    }

    $latencies = [];
    $roundSeconds = [];
    $started = hrtime(true);

    for ($round = 0; $round < $rounds; $round++) {
        $roundStarted = hrtime(true);

        for ($i = 0; $i < $iterations; $i++) {
            $opStarted = hrtime(true);
            $operation($i);
            $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;
        }

        $roundSeconds[] = max(PHP_FLOAT_EPSILON, (hrtime(true) - $roundStarted) / 1_000_000_000);
    }

    $elapsed = (hrtime(true) - $started) / 1_000_000_000;
    sort($latencies, SORT_NUMERIC);
    $count = count($latencies);
    $sum = 0.0;

    foreach ($latencies as $latency) {
        $sum += (float) $latency;
    }

    $p99Index = (int) ceil($count * 0.99) - 1;
    $p99Index = max(0, min($count - 1, $p99Index));

    $GLOBALS['searchLastResult'] = [
        'round_seconds' => $roundSeconds,
        'latencies_ms' => $latencies,
        'warmup_iterations' => $warmupIterations,
        'warmup_seconds' => $warmupSeconds,
    ];

    return [
        'seconds' => $elapsed,
        'round_seconds' => $roundSeconds,
        'avg_ms' => $count > 0 ? $sum / $count : 0.0,
        'p99_ms' => $count > 0 ? $latencies[$p99Index] : 0.0,
    ];
}

function searchEnvUrl(string $name, string $default): string
{
    $value = getenv($name);

    return is_string($value) && $value !== '' ? $value : $default;
}

function runQdrantBenchmark(bool $quick): void
{
    $package = 'qdrant';
    $names = [
        'qdrant_upsert',
        'qdrant_retrieve',
        'qdrant_search',
        'qdrant_scroll',
        'qdrant_set_payload',
        'qdrant_delete_points',
    ];
    $completed = [];
    $emitCompleted = static function (string $benchmark) use (&$completed): void {
        $completed[$benchmark] = true;
    };
    $qdrantUrl = searchEnvUrl('QDRANT_URL', 'http://qdrant:6333');
    $client = new QdrantClient(
        $qdrantUrl,
        null,
        null,
        new HttpClientOptions(
            connectTimeout: 2.0,
            requestTimeout: 3.0,
            idleTimeout: 2.0,
        ),
        allowInsecureHttp: str_starts_with(strtolower($qdrantUrl), 'http://'),
    );
    $collection = 'bench_' . bin2hex(random_bytes(6));
    $created = false;

    try {
        try {
            $client->listCollections();
        } catch (Throwable $error) {
            foreach ($names as $name) {
                emitSearchSkipped($name, $package, $error->getMessage());
            }

            return;
        }

        $seedPoints = $quick ? 100 : 300;
        $iterations = $quick ? 200 : 1000;
        $upsertBatchSize = 10;
        $upsertRounds = $quick ? 20 : 100;

        $client->createCollection($collection, 4, 'Cosine');
        $created = true;

        $seedBatch = [];

        for ($i = 1; $i <= $seedPoints; $i++) {
            $seedBatch[] = [
                'id' => $i,
                'vector' => [
                    round(cos($i * 0.13), 6),
                    round(sin($i * 0.13), 6),
                    round(cos($i * 0.29), 6),
                    round(sin($i * 0.29), 6),
                ],
                'payload' => [
                    'category' => $i % 2 === 0 ? 'even' : 'odd',
                    'label' => 'point_' . $i,
                    'price' => $i * 1.5,
                ],
            ];

            if (count($seedBatch) >= 50) {
                $client->upsert($collection, $seedBatch, true);
                $seedBatch = [];
            }
        }

        if ($seedBatch !== []) {
            $client->upsert($collection, $seedBatch, true);
        }

        $deleteTargets = [];

        for ($i = 0; $i < $iterations; $i++) {
            $deleteTargets[] = 500000 + $i;
        }

        foreach (array_chunk($deleteTargets, 50) as $chunk) {
            $points = [];

            foreach ($chunk as $id) {
                $points[] = [
                    'id' => $id,
                    'vector' => [1.0, 0.0, 0.0, 0.0],
                    'payload' => ['category' => 'delete', 'label' => 'delete_' . $id],
                ];
            }

            $client->upsert($collection, $points, true);
        }

        $upsertBatches = [];
        $nextId = 1000;

        for ($round = 0; $round < $upsertRounds; $round++) {
            $batch = [];

            for ($j = 0; $j < $upsertBatchSize; $j++) {
                $batch[] = [
                    'id' => $nextId,
                    'vector' => [cos($nextId), sin($nextId), 0.25, 0.5],
                    'payload' => ['category' => 'upsert', 'label' => 'upsert_' . $nextId],
                ];
                $nextId++;
            }

            $upsertBatches[] = $batch;
        }

        $result = measureSearchLoop($upsertRounds, static function (int $index) use ($client, $collection, $upsertBatches): void {
            $client->upsert($collection, $upsertBatches[$index], true);
        }, false);
        $upsertOps = $upsertRounds * $upsertBatchSize;
        emitSearchResult(
            'qdrant_upsert',
            $package,
            $upsertOps,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            sprintf('ops=points, batches=%d, batch_size=%d, wait=true', $upsertRounds, $upsertBatchSize),
        );
        $emitCompleted('qdrant_upsert');

        $retrieveIds = [];

        for ($i = 1; $i <= min(10, $seedPoints); $i++) {
            $retrieveIds[] = $i;
        }

        $result = measureSearchLoop($iterations, static function () use ($client, $collection, $retrieveIds): void {
            $client->retrieve($collection, $retrieveIds);
        });
        emitSearchResult(
            'qdrant_retrieve',
            $package,
            $iterations,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            sprintf('ops=requests, ids=%d, with_payload=true, with_vector=true', count($retrieveIds)),
        );
        $emitCompleted('qdrant_retrieve');

        $result = measureSearchLoop($iterations, static function () use ($client, $collection): void {
            $client->search($collection, [1.0, 0.0, 0.0, 0.0], 10);
        });
        emitSearchResult(
            'qdrant_search',
            $package,
            $iterations,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            'ops=requests, vector_size=4, limit=10',
        );
        $emitCompleted('qdrant_search');

        $result = measureSearchLoop($iterations, static function () use ($client, $collection): void {
            $client->scroll($collection, [
                'limit' => 20,
                'with_payload' => true,
                'with_vector' => false,
            ]);
        });
        emitSearchResult(
            'qdrant_scroll',
            $package,
            $iterations,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            'ops=requests, limit=20, with_payload=true, with_vector=false',
        );
        $emitCompleted('qdrant_scroll');

        $result = measureSearchLoop($iterations, static function () use ($client, $collection): void {
            $client->setPayload($collection, ['tag' => 'updated', 'counter' => 1], [1], true);
        }, false);
        emitSearchResult(
            'qdrant_set_payload',
            $package,
            $iterations,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            'ops=requests, points=1, wait=true',
        );
        $emitCompleted('qdrant_set_payload');

        $result = measureSearchLoop($iterations, static function (int $index) use ($client, $collection, $deleteTargets): void {
            $client->deletePoints($collection, [$deleteTargets[$index]], true);
        }, false);
        emitSearchResult(
            'qdrant_delete_points',
            $package,
            $iterations,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            'ops=requests, points_per_request=1, wait=true',
        );
        $emitCompleted('qdrant_delete_points');
    } catch (Throwable $error) {
        foreach ($names as $name) {
            if (!isset($completed[$name])) {
                emitSearchSkipped($name, $package, $error->getMessage());
                $completed[$name] = true;
            }
        }
    } finally {
        if ($created) {
            try {
                $client->deleteCollection($collection);
            } catch (Throwable) {
            }
        }

        try {
            $client->close();
        } catch (Throwable) {
        }
    }
}

function runManticoreBenchmark(bool $quick): void
{
    $package = 'manticore';
    $names = [
        'manticore_sql',
        'manticore_search',
        'manticore_insert',
        'manticore_insert_many',
        'manticore_update',
        'manticore_delete',
    ];
    $completed = [];
    $emitCompleted = static function (string $benchmark) use (&$completed): void {
        $completed[$benchmark] = true;
    };
    $manticoreUrl = searchEnvUrl('MANTICORE_URL', 'http://manticore:9308');
    $client = new ManticoreClient(
        $manticoreUrl,
        null,
        new HttpClientOptions(
            connectTimeout: 2.0,
            requestTimeout: 3.0,
            idleTimeout: 2.0,
        ),
        allowInsecureHttp: str_starts_with(strtolower($manticoreUrl), 'http://'),
    );
    $table = 'bench_' . bin2hex(random_bytes(6));
    $created = false;

    try {
        try {
            $client->sql('SHOW TABLES');
        } catch (Throwable $error) {
            foreach ($names as $name) {
                emitSearchSkipped($name, $package, $error->getMessage());
            }

            return;
        }

        $seedDocuments = $quick ? 100 : 300;
        $iterations = $quick ? 200 : 1000;
        $insertManyBatchSize = 10;
        $insertManyRounds = $quick ? 20 : 50;

        $client->createTable($table, [
            'title' => 'text',
            'price' => 'float',
            'category' => 'string',
        ]);
        $created = true;

        $seed = [];

        for ($i = 1; $i <= $seedDocuments; $i++) {
            $seed[] = [
                'id' => $i,
                'title' => 'document number ' . $i . ($i % 3 === 0 ? ' searchable alpha' : ''),
                'price' => $i * 1.25,
                'category' => $i % 2 === 0 ? 'even' : 'odd',
            ];

            if (count($seed) >= 50) {
                $client->insertMany($table, $seed);
                $seed = [];
            }
        }

        if ($seed !== []) {
            $client->insertMany($table, $seed);
        }

        $deleteTargets = [];

        for ($i = 0; $i < $iterations; $i++) {
            $deleteTargets[] = 400000 + $i;
        }

        $deleteSeed = [];

        foreach ($deleteTargets as $id) {
            $deleteSeed[] = [
                'id' => $id,
                'title' => 'delete target ' . $id,
                'price' => 1.0,
                'category' => 'delete',
            ];
        }

        foreach (array_chunk($deleteSeed, 50) as $chunk) {
            $client->insertMany($table, $chunk);
        }

        $sqlQuery = 'SELECT id, title FROM ' . $table . ' LIMIT 100';
        $result = measureSearchLoop($iterations, static function () use ($client, $sqlQuery): void {
            $client->sql($sqlQuery);
        });
        emitSearchResult(
            'manticore_sql',
            $package,
            $iterations,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            'ops=requests, query=SELECT id, title LIMIT 100',
        );
        $emitCompleted('manticore_sql');

        $result = measureSearchLoop($iterations, static function () use ($client, $table): void {
            $client->search($table, [
                'query' => ['match_all' => []],
                'limit' => 10,
            ]);
        });
        emitSearchResult(
            'manticore_search',
            $package,
            $iterations,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            'ops=requests, query=match_all, limit=10',
        );
        $emitCompleted('manticore_search');

        $rounds = \Renesans\Benchmarks\BenchmarkRunner::roundsForMode($quick ? 'quick' : 'full');
        $insertDocuments = [];

        for ($i = 0; $i < $iterations * $rounds; $i++) {
            $insertDocuments[] = [
                'id' => 200000 + $i,
                'title' => 'inserted document ' . $i,
                'price' => 10.0 + $i,
                'category' => 'insert',
            ];
        }

        $insertIndex = 0;
        $result = measureSearchLoop($iterations, static function (int $index) use ($client, $table, $insertDocuments, &$insertIndex): void {
            $client->insert($table, $insertDocuments[$insertIndex++]);
        }, false);
        emitSearchResult(
            'manticore_insert',
            $package,
            $iterations,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            'ops=requests, documents_per_request=1',
        );
        $emitCompleted('manticore_insert');

        $insertBatches = [];
        $nextBulkId = 300000;

        for ($round = 0; $round < $insertManyRounds * $rounds; $round++) {
            $batch = [];

            for ($j = 0; $j < $insertManyBatchSize; $j++) {
                $batch[] = [
                    'id' => $nextBulkId,
                    'title' => 'bulk inserted document ' . $nextBulkId,
                    'price' => 2.5 + $j,
                    'category' => 'bulk',
                ];
                $nextBulkId++;
            }

            $insertBatches[] = $batch;
        }

        $batchIndex = 0;
        $result = measureSearchLoop($insertManyRounds, static function (int $index) use ($client, $table, $insertBatches, &$batchIndex): void {
            $client->insertMany($table, $insertBatches[$batchIndex++]);
        }, false);
        $insertManyOps = $insertManyRounds * $insertManyBatchSize;
        emitSearchResult(
            'manticore_insert_many',
            $package,
            $insertManyOps,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            sprintf('ops=documents, batches=%d, batch_size=%d', $insertManyRounds, $insertManyBatchSize),
        );
        $emitCompleted('manticore_insert_many');

        $result = measureSearchLoop($iterations, static function (int $index) use ($client, $table): void {
            $client->update($table, $index + 1, ['price' => 100.0 + $index, 'category' => 'updated']);
        }, false);
        emitSearchResult(
            'manticore_update',
            $package,
            $iterations,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            'ops=requests, documents_per_request=1',
        );
        $emitCompleted('manticore_update');

        $result = measureSearchLoop($iterations, static function (int $index) use ($client, $table, $deleteTargets): void {
            $client->delete($table, $deleteTargets[$index]);
        }, false);
        emitSearchResult(
            'manticore_delete',
            $package,
            $iterations,
            $result['seconds'],
            $result['avg_ms'],
            $result['p99_ms'],
            'ops=requests, ids_per_request=1',
        );
        $emitCompleted('manticore_delete');
    } catch (Throwable $error) {
        foreach ($names as $name) {
            if (!isset($completed[$name])) {
                emitSearchSkipped($name, $package, $error->getMessage());
                $completed[$name] = true;
            }
        }
    } finally {
        if ($created) {
            try {
                $client->dropTable($table);
            } catch (Throwable) {
            }
        }

        try {
            $client->close();
        } catch (Throwable) {
        }
    }
}

$quick = in_array('--quick', $argv, true);
$GLOBALS['benchQuick'] = $quick;
runQdrantBenchmark($quick);
runManticoreBenchmark($quick);
