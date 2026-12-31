<?php

declare(strict_types=1);

namespace Renesans\Benchmarks\MongoDbBench {
    use DateTimeImmutable;
    use Renesans\MongoDb\Odm\Attribute\Document;
    use Renesans\MongoDb\Odm\Attribute\Field;
    use Renesans\MongoDb\Odm\Attribute\Id;
    use Renesans\MongoDb\Odm\Attribute\Reference;

    #[Document('mongodb_bench_profiles')]
    final class BenchProfile
    {
        #[Id]
        public string $id;

        #[Field]
        public string $bio = '';
    }

    #[Document('mongodb_bench_users')]
    final class BenchUser
    {
        #[Id]
        public string $id;

        #[Field]
        public string $name = '';

        #[Field(name: 'age_years')]
        public int $age = 0;

        #[Field]
        public ?string $email = null;

        #[Field]
        public ?DateTimeImmutable $createdAt = null;

        #[Reference(targetDocument: BenchProfile::class)]
        public ?BenchProfile $profile = null;

        #[Reference(targetDocument: BenchProfile::class, name: 'profile_ids', many: true)]
        public array $profiles = [];
    }
}

namespace {
    use Renesans\Benchmarks\MongoDbBench\BenchProfile;
    use Renesans\Benchmarks\MongoDbBench\BenchUser;
    use Renesans\Coroutine\Coroutine;
    use Renesans\EventLoop\EventLoop;
    use Renesans\EventLoop\Loop;
    use Renesans\MongoDb\Bson\Binary;
    use Renesans\MongoDb\Bson\Decoder;
    use Renesans\MongoDb\Bson\Encoder;
    use Renesans\MongoDb\Bson\Int64;
    use Renesans\MongoDb\Bson\ObjectId;
    use Renesans\MongoDb\MongoClient;
    use Renesans\MongoDb\MongoClientOptions;
    use Renesans\MongoDb\Odm\DocumentManager;
    use Time\Duration;
    use function Renesans\Coroutine\async;
    use function Renesans\Coroutine\await;

    ini_set('display_errors', 'stderr');
    error_reporting(E_ALL);

    require dirname(__DIR__, 2) . '/vendor/autoload.php';
    require dirname(__DIR__, 3) . '/vendor/autoload.php';

    const PACKAGE_DRIVER = 'mongodb';
    const PACKAGE_ODM = 'mongodb-odm';

    function emitBenchmark(
        string $benchmark,
        string $package,
        int $ops,
        float $seconds,
        ?array $latenciesMs,
        string $notes,
    ): void {
        $seconds = max($seconds, 0.000000001);
        $opsPerSec = $ops > 0 ? $ops / $seconds : 0.0;
        $avg = null;
        $p99 = null;

        if ($latenciesMs !== null && $latenciesMs !== []) {
            $sorted = array_values($latenciesMs);
            sort($sorted, SORT_NUMERIC);
            $count = count($sorted);
            $avg = array_sum($sorted) / $count;
            $index = (int) ceil($count * 0.99) - 1;
            $index = max(0, min($count - 1, $index));
            $p99 = $sorted[$index];
        }

        $record = \Renesans\Benchmarks\BenchmarkRunner::adapterRecord([
            'benchmark' => $benchmark,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $opsPerSec,
            'rtt_avg_ms' => $avg,
            'rtt_p99_ms' => $p99,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ], !empty($GLOBALS['benchQuick']) ? 'quick' : 'full', $latenciesMs ?? []);

        fwrite(STDOUT, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    function emitSkipped(string $benchmark, string $package, string $reason): void
    {
        $record = [
            'benchmark' => $benchmark,
            'package' => $package,
            'skipped' => true,
            'reason' => $reason,
        ];

        fwrite(STDOUT, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    function envValue(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }

    function elapsedMs(int $startNs): float
    {
        return (hrtime(true) - $startNs) / 1_000_000;
    }

    function bsonSampleDocument(): array
    {
        return [
            '_id' => ObjectId::fromHex('0123456789abcdef01234567'),
            'string' => 'The quick brown fox jumps over the lazy dog ' . str_repeat('renesans-', 8),
            'int32' => 123456,
            'int64' => new Int64(9_000_000_000_000),
            'big_int' => 5000000000,
            'double' => 3.141592653589793,
            'bool_true' => true,
            'bool_false' => false,
            'null' => null,
            'date' => new DateTimeImmutable('2024-01-02T03:04:05.678Z'),
            'binary' => new Binary("\x00\x01\x02\x03\x04\x05\x06\x07", 0),
            'nested' => [
                'a' => 1,
                'b' => 'two',
                'c' => [
                    'd' => 3.5,
                    'e' => [true, false, null],
                ],
            ],
            'list' => [
                1,
                'two',
                3.5,
                ['deep' => new Int64(42)],
                true,
                null,
                ObjectId::fromHex('fedcba9876543210fedcba98'),
            ],
            'oid2' => ObjectId::fromHex('fedcba9876543210fedcba98'),
        ];
    }

    function runBsonBench(string $package, bool $quick): void
    {
        $document = bsonSampleDocument();
        $encoded = Encoder::encodeDocument($document);
        $iterations = $quick ? 4000 : 40000;

        $start = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            Encoder::encodeDocument($document);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'bson_encode_document',
            $package,
            $iterations,
            $seconds,
            null,
            'all BSON types, nested docs, list, ObjectId, DateTime, Binary, int32/int64, double, bool, null; encoded bytes=' . strlen($encoded),
        );

        $start = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            Decoder::decodeDocument($encoded);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'bson_decode_document',
            $package,
            $iterations,
            $seconds,
            null,
            'all BSON types, nested docs, list, ObjectId, DateTime, Binary, int32/int64, double, bool, null; encoded bytes=' . strlen($encoded),
        );
    }

    function seedDocuments(int $count): array
    {
        $documents = [];
        $base = new DateTimeImmutable('2024-01-01T00:00:00.000Z');

        for ($i = 0; $i < $count; $i++) {
            $documents[] = [
                'name' => 'user-' . $i,
                'group' => $i % 10,
                'score' => $i,
                'active' => ($i % 2) === 0,
                'tags' => ['tag-' . ($i % 5), 'common'],
                'meta' => ['seq' => $i, 'ratio' => $i / 100],
                'createdAt' => $base->modify('+' . $i . ' seconds'),
            ];
        }

        return $documents;
    }

    function driverSkipped(string $reason): void
    {
        $names = [
            'driver_insert_many',
            'driver_find_filter',
            'driver_find_one',
            'driver_aggregate_group',
            'driver_update_one',
            'driver_update_many',
            'driver_count_documents',
            'driver_concurrent_find_count',
            'odm_insert_persist_flush',
            'odm_find_id_identity_map',
            'odm_find_id_after_clear',
            'odm_update_flush',
            'odm_find_by_criteria_sort_limit',
        ];

        foreach ($names as $name) {
            $package = str_starts_with($name, 'odm_') ? PACKAGE_ODM : PACKAGE_DRIVER;
            emitSkipped($name, $package, $reason);
        }
    }

    function runDriverBench(MongoClient $client, string $databaseName, bool $quick): void
    {
        $database = $client->selectDatabase($databaseName);
        $collection = $database->collection('mongodb_bench_items');
        $collection->drop();

        $docCount = $quick ? 200 : 1000;
        $batchSize = $quick ? 50 : 200;
        $batches = (int) ($docCount / $batchSize);
        $latencies = [];
        $allIds = [];
        $insertedDocs = 0;
        $insertStart = hrtime(true);

        for ($b = 0; $b < $batches; $b++) {
            $docs = seedDocuments($batchSize);
            $start = hrtime(true);
            $ids = $collection->insertMany($docs);
            $latencies[] = elapsedMs($start);
            foreach ($ids as $id) {
                $allIds[] = $id;
            }
            $insertedDocs += count($ids);
        }

        $insertSeconds = (hrtime(true) - $insertStart) / 1_000_000_000;
        emitBenchmark(
            'driver_insert_many',
            PACKAGE_DRIVER,
            $insertedDocs,
            $insertSeconds,
            $latencies,
            'batches=' . $batches . ', batch_size=' . $batchSize . ', ops are inserted documents, rtt is per insertMany call',
        );

        $ops = $quick ? 40 : 200;
        $latencies = [];
        $returned = 0;
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $opStart = hrtime(true);
            $docs = $collection->find(['group' => $i % 10])->toArray();
            $latencies[] = elapsedMs($opStart);
            $returned = count($docs);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'driver_find_filter',
            PACKAGE_DRIVER,
            $ops,
            $seconds,
            $latencies,
            'simple equality filter + toArray, docs_returned=' . $returned,
        );

        $ops = $quick ? 150 : 1000;
        $latencies = [];
        $idCount = count($allIds);
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $opStart = hrtime(true);
            $collection->findOne(['_id' => $allIds[$i % $idCount]]);
            $latencies[] = elapsedMs($opStart);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'driver_find_one',
            PACKAGE_DRIVER,
            $ops,
            $seconds,
            $latencies,
            'findOne by _id',
        );

        $ops = $quick ? 20 : 200;
        $latencies = [];
        $pipeline = [
            ['$match' => ['active' => true, 'score' => ['$gte' => 0]]],
            ['$group' => ['_id' => '$group', 'total' => ['$sum' => '$score'], 'count' => ['$sum' => 1]]],
            ['$sort' => ['_id' => 1]],
        ];
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $opStart = hrtime(true);
            $collection->aggregate($pipeline)->toArray();
            $latencies[] = elapsedMs($opStart);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'driver_aggregate_group',
            PACKAGE_DRIVER,
            $ops,
            $seconds,
            $latencies,
            '$match/$group/$sort pipeline, total_docs=' . $docCount,
        );

        $ops = $quick ? 100 : 1000;
        $latencies = [];
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $opStart = hrtime(true);
            $collection->updateOne(
                ['_id' => $allIds[$i % $idCount]],
                ['$inc' => ['counter' => 1]],
            );
            $latencies[] = elapsedMs($opStart);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'driver_update_one',
            PACKAGE_DRIVER,
            $ops,
            $seconds,
            $latencies,
            'updateOne by _id with $inc',
        );

        $ops = $quick ? 20 : 200;
        $latencies = [];
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $opStart = hrtime(true);
            $collection->updateMany(
                ['group' => $i % 10],
                ['$inc' => ['bulk_counter' => 1]],
            );
            $latencies[] = elapsedMs($opStart);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'driver_update_many',
            PACKAGE_DRIVER,
            $ops,
            $seconds,
            $latencies,
            'updateMany by group with $inc, total_docs=' . $docCount,
        );

        $ops = $quick ? 150 : 1000;
        $latencies = [];
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $opStart = hrtime(true);
            $collection->countDocuments(['group' => $i % 10]);
            $latencies[] = elapsedMs($opStart);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'driver_count_documents',
            PACKAGE_DRIVER,
            $ops,
            $seconds,
            $latencies,
            'countDocuments with group filter',
        );

        $coroutines = $quick ? 4 : 8;
        $perCoroutine = $quick ? 30 : 100;
        $warmup = [];
        for ($c = 0; $c < $coroutines; $c++) {
            $warmup[] = async(static function () use ($collection): int {
                return $collection->countDocuments(['group' => 0]);
            });
        }
        foreach ($warmup as $future) {
            await($future);
        }

        $latencies = [];
        $ops = $coroutines * $perCoroutine;
        $start = hrtime(true);
        $futures = [];
        for ($c = 0; $c < $coroutines; $c++) {
            $futures[] = async(static function () use ($collection, $perCoroutine, $allIds, $idCount, &$latencies, $c): int {
                $done = 0;
                for ($i = 0; $i < $perCoroutine; $i++) {
                    $opStart = hrtime(true);
                    if ((($i + $c) % 2) === 0) {
                        $collection->findOne(['_id' => $allIds[($i + $c) % $idCount]]);
                    } else {
                        $collection->countDocuments(['group' => ($i + $c) % 10]);
                    }
                    $latencies[] = elapsedMs($opStart);
                    $done++;
                }

                return $done;
            });
        }
        foreach ($futures as $future) {
            await($future);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'driver_concurrent_find_count',
            PACKAGE_DRIVER,
            $ops,
            $seconds,
            $latencies,
            'coroutines=' . $coroutines . ', ops_per_coroutine=' . $perCoroutine . ', single MongoClient, mix findOne/countDocuments',
        );
    }

    function makeBenchUser(int $i): BenchUser
    {
        $user = new BenchUser();
        $user->name = 'odm-user-' . $i;
        $user->age = 18 + ($i % 50);
        $user->email = 'odm-' . $i . '@example.com';
        $user->createdAt = new DateTimeImmutable('2024-01-01T00:00:00.000Z +' . $i . ' seconds');
        $user->profile = null;
        $user->profiles = [];

        return $user;
    }

    function runOdmBench(MongoClient $client, string $databaseName, bool $quick): void
    {
        $database = $client->selectDatabase($databaseName);
        $database->collection('mongodb_bench_users')->drop();
        $database->collection('mongodb_bench_profiles')->drop();
        $manager = new DocumentManager($client, $databaseName);

        $docCount = $quick ? 100 : 1000;
        $batchSize = $quick ? 20 : 100;
        $batches = (int) ($docCount / $batchSize);
        $latencies = [];
        $ids = [];
        $persisted = 0;
        $start = hrtime(true);

        for ($b = 0; $b < $batches; $b++) {
            $documents = [];
            for ($i = 0; $i < $batchSize; $i++) {
                $documents[] = makeBenchUser($b * $batchSize + $i);
            }

            $opStart = hrtime(true);
            foreach ($documents as $document) {
                $manager->persist($document);
            }
            $manager->flush();
            $latencies[] = elapsedMs($opStart);

            foreach ($documents as $document) {
                $ids[] = $document->id;
                $persisted++;
            }
        }

        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'odm_insert_persist_flush',
            PACKAGE_ODM,
            $persisted,
            $seconds,
            $latencies,
            'batches=' . $batches . ', batch_size=' . $batchSize . ', ops are persisted documents, rtt is per persist+flush batch',
        );

        $manager->clear();
        $id = $ids[0];
        $identityKeep = $manager->find(BenchUser::class, $id);

        if (!$identityKeep instanceof BenchUser) {
            emitSkipped('odm_find_id_identity_map', PACKAGE_ODM, 'document was not found for identity map benchmark');
        }

        $ops = $quick ? 300 : 3000;
        $latencies = [];
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $opStart = hrtime(true);
            $manager->find(BenchUser::class, $id);
            $latencies[] = elapsedMs($opStart);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'odm_find_id_identity_map',
            PACKAGE_ODM,
            $ops,
            $seconds,
            $latencies,
            'repeated find(id) served from identity map',
        );

        $ops = $quick ? 60 : 300;
        $latencies = [];
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $manager->clear();
            $opStart = hrtime(true);
            $manager->find(BenchUser::class, $id);
            $latencies[] = elapsedMs($opStart);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'odm_find_id_after_clear',
            PACKAGE_ODM,
            $ops,
            $seconds,
            $latencies,
            'clear() + find(id) per op: query + hydration + snapshot',
        );

        $manager->clear();
        $user = $manager->find(BenchUser::class, $ids[1]);
        if ($user instanceof BenchUser) {
            $ops = $quick ? 200 : 300;
            $latencies = [];
            $start = hrtime(true);
            for ($i = 0; $i < $ops; $i++) {
                $user->age++;
                $opStart = hrtime(true);
                $manager->flush();
                $latencies[] = elapsedMs($opStart);
            }
            $seconds = (hrtime(true) - $start) / 1_000_000_000;
            emitBenchmark(
                'odm_update_flush',
                PACKAGE_ODM,
                $ops,
                $seconds,
                $latencies,
                'modify age field + flush() per op, dirty checking and updateOne',
            );
        } else {
            emitSkipped('odm_update_flush', PACKAGE_ODM, 'document was not found for update benchmark');
        }

        $ops = $quick ? 30 : 200;
        $latencies = [];
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $manager->clear();
            $opStart = hrtime(true);
            $result = $manager->findBy(
                BenchUser::class,
                ['age' => ['$gte' => (($i % 20) + 18)]],
                limit: 10,
                offset: 0,
                sort: ['age' => 1],
            );
            $latencies[] = elapsedMs($opStart);
        }
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitBenchmark(
            'odm_find_by_criteria_sort_limit',
            PACKAGE_ODM,
            $ops,
            $seconds,
            $latencies,
            'clear() + findBy(age gte, limit=10, sort age) per op, hydrates 10 docs',
        );
    }

    function runAll(bool $quick): void
    {
        runBsonBench(PACKAGE_DRIVER, $quick);

        $databaseName = envValue('MONGO_DATABASE', 'renesans_bench');
        $password = getenv('MONGO_PASSWORD');

        if (!is_string($password) || $password === '') {
            driverSkipped('MONGO_PASSWORD is not configured; set it in .env (openssl rand -hex 32)');

            return;
        }

        $options = new MongoClientOptions(
            host: envValue('MONGO_HOST', 'mongo'),
            port: (int) envValue('MONGO_PORT', '27017'),
            username: envValue('MONGO_USER', 'renesans'),
            password: $password,
            authSource: envValue('MONGO_AUTH_SOURCE', 'admin'),
            defaultDatabase: $databaseName,
            connectTimeout: 3.0,
            requestTimeout: 3.0,
            appName: 'renesans-mongodb-bench',
            tls: false,
        );

        $client = new MongoClient($options);
        $connected = false;

        try {
            $client->selectDatabase($databaseName)->drop();
            $connected = true;

            runDriverBench($client, $databaseName, $quick);
            runOdmBench($client, $databaseName, $quick);
        } catch (\Throwable $error) {
            fwrite(STDERR, 'MongoDB benchmark error: ' . $error::class . ': ' . $error->getMessage() . "\n");

            if (!$connected) {
                driverSkipped('MongoDB unavailable: ' . $error->getMessage());
            } else {
                throw $error;
            }
        } finally {
            try {
                if ($connected) {
                    $client->command($databaseName, ['dropDatabase' => 1]);
                }
            } catch (\Throwable $error) {
                fwrite(STDERR, 'MongoDB cleanup drop failed: ' . $error->getMessage() . "\n");
            }

            try {
                $client->close();
            } catch (\Throwable $error) {
                fwrite(STDERR, 'MongoDB close failed: ' . $error->getMessage() . "\n");
            }
        }
    }

    $quick = in_array('--quick', $argv, true);
    $GLOBALS['benchQuick'] = $quick;
    $loop = new EventLoop();
    Loop::set($loop);
    $result = null;
    $error = null;
    $settled = false;
    $coroutine = Coroutine::createOn($loop, static function () use (&$result, $quick): void {
        runAll($quick);
        $result = true;
    });
    $coroutine->onComplete(static function (bool $fulfilled, mixed $value) use (&$error, &$settled): void {
        $settled = true;
        if (!$fulfilled) {
            $error = $value instanceof \Throwable ? $value : new \RuntimeException((string) $value);
        }
    });

    $deadline = hrtime(true) + (int) (90.0 * 1_000_000_000);
    while (!$settled) {
        $now = hrtime(true);
        if ($now >= $deadline) {
            fwrite(STDERR, "MongoDB benchmark timed out\n");
            break;
        }
        $remaining = min(20_000_000, max(1, $deadline - $now));
        $loop->runOnce(Duration::fromNanoseconds($remaining));
    }

    Loop::reset();

    if ($error !== null) {
        fwrite(STDERR, 'MongoDB benchmark failed: ' . $error->getMessage() . "\n");
        exit(1);
    }

    if (!$settled) {
        exit(1);
    }
}
