<?php

declare(strict_types=1);

namespace Renesans\Benchmarks\PackageOrm;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Mysql\MysqlDriver;
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\Attribute\ManyToOne;
use Renesans\Orm\Attribute\OneToMany;
use Renesans\Orm\Collection\ArrayCollection;
use Renesans\Orm\Collection\Collection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Internal\SqlHelper;
use Renesans\Orm\Metadata\MetadataFactory;
use Renesans\Orm\QueryBuilder;
use Renesans\Orm\SchemaTool;
use Throwable;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

#[Entity(table: 'bench_orm_items')]
class BenchItem
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[Column(type: 'int')]
    private int $value = 0;

    #[Column(type: 'bool')]
    private bool $active = true;

    #[Column(type: 'string', length: 50)]
    private string $category = 'default';

    public function __construct(string $name = '', int $value = 0, bool $active = true, string $category = 'default')
    {
        $this->name = $name;
        $this->value = $value;
        $this->active = $active;
        $this->category = $category;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getValue(): int
    {
        return $this->value;
    }

    public function setValue(int $value): void
    {
        $this->value = $value;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function setCategory(string $category): void
    {
        $this->category = $category;
    }
}

#[Entity(table: 'bench_orm_parents')]
class BenchParent
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[OneToMany(targetEntity: BenchChild::class, mappedBy: 'parent')]
    private Collection $children;

    public function __construct(string $name = '')
    {
        $this->name = $name;
        $this->children = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getChildren(): Collection
    {
        return $this->children;
    }
}

#[Entity(table: 'bench_orm_children')]
class BenchChild
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $title = '';

    #[ManyToOne(targetEntity: BenchParent::class, inversedBy: 'children', nullable: true)]
    private ?BenchParent $parent = null;

    public function __construct(string $title = '')
    {
        $this->title = $title;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function getParent(): ?BenchParent
    {
        return $this->parent;
    }

    public function setParent(?BenchParent $parent): void
    {
        $this->parent = $parent;
    }
}

#[Entity(table: 'bench_orm_meta_1')]
class BenchMeta1
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 50)]
    private string $title = '';

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }
}

#[Entity(table: 'bench_orm_meta_2')]
class BenchMeta2
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'int')]
    private int $code = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): int
    {
        return $this->code;
    }
}

#[Entity(table: 'bench_orm_meta_3')]
class BenchMeta3
{
    #[Column(type: 'string', primary: true, length: 36)]
    private string $uuid = '';

    #[Column(type: 'string', length: 100, nullable: true)]
    private ?string $label = null;

    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }
}

#[Entity(table: 'bench_orm_meta_4')]
class BenchMeta4
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'bool')]
    private bool $enabled = false;

    #[Column(type: 'int')]
    private int $version = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getVersion(): int
    {
        return $this->version;
    }
}

#[Entity(table: 'bench_orm_meta_5')]
class BenchMeta5
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'float', nullable: true)]
    private ?float $amount = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAmount(): ?float
    {
        return $this->amount;
    }
}

function metadataClasses(): array
{
    return [
        BenchItem::class,
        BenchParent::class,
        BenchChild::class,
        BenchMeta1::class,
        BenchMeta2::class,
        BenchMeta3::class,
        BenchMeta4::class,
        BenchMeta5::class,
    ];
}

function emit(array $record): void
{
    $json = json_encode(
        $record,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
    );
    fwrite(STDOUT, $json . "\n");
}

function emitSkipped(string $benchmark, string $reason): void
{
    fwrite(STDERR, "[orm] skipped {$benchmark}: {$reason}\n");
    emit([
        'benchmark' => $benchmark,
        'package' => 'renesans/orm',
        'skipped' => true,
        'reason' => $reason,
    ]);
}

function latencyStats(array $latenciesNs): array
{
    $count = count($latenciesNs);

    if ($count === 0) {
        return [null, null];
    }

    $sorted = $latenciesNs;
    sort($sorted, SORT_NUMERIC);
    $sum = 0;

    foreach ($sorted as $value) {
        $sum += $value;
    }

    $avgMs = ($sum / $count) / 1_000_000;
    $p99Index = (int) ceil($count * 0.99) - 1;
    $p99Index = max(0, min($count - 1, $p99Index));
    $p99Ms = $sorted[$p99Index] / 1_000_000;

    return [$avgMs, $p99Ms];
}

function emitResult(
    string $benchmark,
    int $ops,
    float $seconds,
    array $latenciesNs,
    string $notes,
): void {
    $safeSeconds = $seconds > 0.0 ? $seconds : 1e-9;
    [$avgMs, $p99Ms] = latencyStats($latenciesNs);
    $latenciesMs = array_map(static fn (int $value): float => $value / 1_000_000, $latenciesNs);
    emit(\Renesans\Benchmarks\BenchmarkRunner::adapterRecord([
        'benchmark' => $benchmark,
        'package' => 'renesans/orm',
        'ops' => $ops,
        'seconds' => $safeSeconds,
        'ops_per_sec' => $ops / $safeSeconds,
        'rtt_avg_ms' => $avgMs,
        'rtt_p99_ms' => $p99Ms,
        'memory_peak_bytes' => memory_get_peak_usage(true),
        'notes' => $notes,
    ], !empty($GLOBALS['benchQuick']) ? 'quick' : 'full', $latenciesMs));
}

function runScenario(string $benchmark, callable $callback): void
{
    try {
        $callback();
    } catch (Throwable $error) {
        emitSkipped($benchmark, $error::class . ': ' . $error->getMessage());
    }
}

function envValue(string $name, string $default): string
{
    $value = getenv($name);

    return $value === false || $value === '' ? $default : $value;
}

function requiredEnv(string $name): string
{
    $value = getenv($name);

    if (!is_string($value) || $value === '') {
        throw new \RuntimeException($name . ' is not configured; set it in .env (openssl rand -hex 32)');
    }

    return $value;
}

function seedItemsRaw(ConnectionInterface $connection, string $driver, int $count): array
{
    $table = SqlHelper::quoteTable('bench_orm_items', $driver);
    $columns = implode(', ', array_map(
        static fn (string $column): string => SqlHelper::quoteColumn($column, $driver),
        ['name', 'value', 'active', 'category'],
    ));

    $connection->transaction(function () use ($connection, $driver, $table, $columns, $count): void {
        $connection->execute('DELETE FROM ' . $table);
        $batchSize = 50;

        for ($offset = 0; $offset < $count; $offset += $batchSize) {
            $batch = min($batchSize, $count - $offset);
            $rows = [];
            $params = [];

            for ($index = 0; $index < $batch; $index++) {
                $number = $offset + $index;
                $rows[] = '(?, ?, ?, ?)';
                $params[] = 'item-' . $number;
                $params[] = $number;
                $params[] = ($number % 2) === 0;
                $params[] = 'cat-' . ($number % 5);
            }

            $connection->execute(
                'INSERT INTO ' . $table . ' (' . $columns . ') VALUES ' . implode(', ', $rows),
                $params,
            );
        }
    });

    $idColumn = SqlHelper::quoteColumn('id', $driver);
    $rows = $connection->query('SELECT ' . $idColumn . ' FROM ' . $table . ' ORDER BY ' . $idColumn)->rows();
    $ids = [];

    foreach ($rows as $row) {
        $ids[] = (int) ($row['id'] ?? reset($row));
    }

    return $ids;
}

function clearItemsRaw(ConnectionInterface $connection, string $driver): void
{
    $connection->execute('DELETE FROM ' . SqlHelper::quoteTable('bench_orm_items', $driver));
}

function seedRelationsRaw(ConnectionInterface $connection, string $driver, int $parents, int $childrenPerParent): void
{
    $parentTable = SqlHelper::quoteTable('bench_orm_parents', $driver);
    $childTable = SqlHelper::quoteTable('bench_orm_children', $driver);
    $id = SqlHelper::quoteColumn('id', $driver);
    $name = SqlHelper::quoteColumn('name', $driver);
    $title = SqlHelper::quoteColumn('title', $driver);
    $parentId = SqlHelper::quoteColumn('parent_id', $driver);

    $connection->transaction(function () use (
        $connection,
        $parentTable,
        $childTable,
        $id,
        $name,
        $title,
        $parentId,
        $parents,
        $childrenPerParent,
    ): void {
        $connection->execute('DELETE FROM ' . $childTable);
        $connection->execute('DELETE FROM ' . $parentTable);

        for ($parent = 1; $parent <= $parents; $parent++) {
            $connection->execute(
                'INSERT INTO ' . $parentTable . ' (' . $id . ', ' . $name . ') VALUES (?, ?)',
                [$parent, 'parent-' . $parent],
            );

            for ($child = 1; $child <= $childrenPerParent; $child++) {
                $connection->execute(
                    'INSERT INTO ' . $childTable . ' (' . $title . ', ' . $parentId . ') VALUES (?, ?)',
                    ['child-' . $parent . '-' . $child, $parent],
                );
            }
        }
    });
}

function metadataBenchmarks(bool $quick): void
{
    $classes = metadataClasses();
    $classCount = count($classes);
    $warmIterations = $quick ? 300 : 2000;
    $coldIterations = $quick ? 8 : 40;

    runScenario('orm_metadata_load', function () use ($classes, $classCount, $warmIterations): void {
        $factory = new MetadataFactory();

        foreach ($classes as $class) {
            $factory->getMetadata($class);
        }

        for ($warm = 0; $warm < 5; $warm++) {
            foreach ($classes as $class) {
                $factory->getMetadata($class);
            }
        }

        $latencies = [];
        $start = hrtime(true);

        for ($iteration = 0; $iteration < $warmIterations; $iteration++) {
            foreach ($classes as $class) {
                $mark = hrtime(true);
                $metadata = $factory->getMetadata($class);
                $latencies[] = hrtime(true) - $mark;

                if ($metadata->className === '') {
                    throw new \RuntimeException('Empty metadata class name');
                }
            }
        }

        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitResult(
            'orm_metadata_load',
            $warmIterations * $classCount,
            $seconds,
            $latencies,
            'warm: reused MetadataFactory; ' . $classCount . ' entity classes; ops=metadata lookups',
        );
    });

    runScenario('orm_metadata_load_cold', function () use ($classes, $classCount, $coldIterations): void {
        $latencies = [];
        $start = hrtime(true);

        for ($iteration = 0; $iteration < $coldIterations; $iteration++) {
            $factory = new MetadataFactory();

            foreach ($classes as $class) {
                $mark = hrtime(true);
                $metadata = $factory->getMetadata($class);
                $latencies[] = hrtime(true) - $mark;

                if ($metadata->tableName === '') {
                    throw new \RuntimeException('Empty table name');
                }
            }
        }

        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        emitResult(
            'orm_metadata_load_cold',
            $coldIterations * $classCount,
            $seconds,
            $latencies,
            'cold: fresh MetadataFactory per batch; ' . $classCount . ' entity classes; ops=metadata loads (reflection mapping rebuild)',
        );
    });
}

function sqliteBenchmarks(bool $quick, string $tempPath, EventLoop $loop): void
{
    $connection = null;
    $schema = null;

    try {
        $connection = (new SqliteDriver())->connect(
            new ConnectionOptions(
                driver: 'sqlite',
                database: $tempPath,
                options: [
                    'busy_timeout' => 2000,
                    'request_timeout' => 5.0,
                ],
            ),
            $loop,
        );
        $em = new EntityManager($connection);
        $schema = new SchemaTool($em, [BenchItem::class, BenchParent::class, BenchChild::class]);
        $schema->createSchema();
        $driver = SqlHelper::normalizeDriver($connection->getDriverName());

        runScenario('orm_find_by_id', function () use ($em, $connection, $driver, $quick): void {
            $ids = seedItemsRaw($connection, $driver, 20);
            $iterations = $quick ? 150 : 1000;
            $targetId = $ids[0];
            $em->clear();
            $warm = $em->find(BenchItem::class, $targetId);

            if ($warm === null) {
                throw new \RuntimeException('Warmup find returned null');
            }

            $em->clear();
            $latencies = [];
            $start = hrtime(true);

            for ($iteration = 0; $iteration < $iterations; $iteration++) {
                $em->clear();
                $mark = hrtime(true);
                $entity = $em->find(BenchItem::class, $targetId);
                $latencies[] = hrtime(true) - $mark;

                if ($entity === null || $entity->getValue() !== 0) {
                    throw new \RuntimeException('Invalid entity from find');
                }
            }

            $seconds = (hrtime(true) - $start) / 1_000_000_000;
            $em->clear();
            emitResult(
                'orm_find_by_id',
                $iterations,
                $seconds,
                $latencies,
                'ops=queries; clear+find per op; 1 SQL SELECT/op; 20 seeded rows',
            );
        });

        runScenario('orm_persist_flush_insert', function () use ($em, $connection, $driver, $quick): void {
            $em->clear();
            clearItemsRaw($connection, $driver);
            $count = $quick ? 100 : 500;
            $entities = [];
            $start = hrtime(true);

            for ($index = 0; $index < $count; $index++) {
                $entity = new BenchItem('insert-' . $index, $index, ($index % 2) === 0, 'cat-' . ($index % 5));
                $em->persist($entity);
                $entities[] = $entity;
            }

            $em->flush();
            $seconds = (hrtime(true) - $start) / 1_000_000_000;

            if ($entities[0]->getId() === null || $entities[$count - 1]->getId() === null) {
                throw new \RuntimeException('Generated identifiers are missing after insert');
            }

            $em->clear();
            emitResult(
                'orm_persist_flush_insert',
                $count,
                $seconds,
                [],
                'ops=entities; batch persist + single flush in one transaction; 1 INSERT/op',
            );
        });

        runScenario('orm_update_flush', function () use ($em, $connection, $driver, $quick): void {
            $count = $quick ? 50 : 200;
            $ids = seedItemsRaw($connection, $driver, $count);
            $em->clear();
            $latencies = [];
            $start = hrtime(true);

            for ($index = 0; $index < $count; $index++) {
                $em->clear();
                $mark = hrtime(true);
                $entity = $em->find(BenchItem::class, $ids[$index]);

                if ($entity === null) {
                    throw new \RuntimeException('Update target not found');
                }

                $entity->setValue($entity->getValue() + 1);
                $entity->setName('updated-' . $index);
                $em->flush();
                $latencies[] = hrtime(true) - $mark;
            }

            $seconds = (hrtime(true) - $start) / 1_000_000_000;
            $em->clear();
            emitResult(
                'orm_update_flush',
                $count,
                $seconds,
                $latencies,
                'ops=updates; clear+find+mutate+flush per op; 1 SELECT + 1 UPDATE + 2 transaction statements per op',
            );
        });

        runScenario('orm_query_builder_list', function () use ($em, $connection, $driver, $quick): void {
            seedItemsRaw($connection, $driver, 1000);
            $em->clear();
            $iterations = $quick ? 40 : 200;
            $latencies = [];
            $start = hrtime(true);

            for ($iteration = 0; $iteration < $iterations; $iteration++) {
                $mark = hrtime(true);
                $em->clear();
                $result = (new QueryBuilder($em, BenchItem::class, 'e'))
                    ->where('e.active = :active')
                    ->andWhere('e.value >= :min')
                    ->setParameter('active', true)
                    ->setParameter('min', $iteration % 100)
                    ->orderBy('e.value', 'DESC')
                    ->setMaxResults(20)
                    ->getResult();
                $latencies[] = hrtime(true) - $mark;

                if (count($result) !== 20) {
                    throw new \RuntimeException('Unexpected query builder result count: ' . count($result));
                }
            }

            $seconds = (hrtime(true) - $start) / 1_000_000_000;
            $em->clear();
            emitResult(
                'orm_query_builder_list',
                $iterations,
                $seconds,
                $latencies,
                'ops=queries; fresh QueryBuilder per op; where+orderBy+limit; 1000 seeded rows; 20 hydrated entities/op; 1 SQL SELECT/op',
            );
        });

        runScenario('orm_lazy_relation', function () use ($em, $connection, $driver, $quick): void {
            seedRelationsRaw($connection, $driver, 20, 5);
            $em->clear();
            $rounds = $quick ? 30 : 200;
            $latencies = [];
            $start = hrtime(true);

            for ($round = 0; $round < $rounds; $round++) {
                $mark = hrtime(true);
                $em->clear();
                $parent = $em->find(BenchParent::class, 1);

                if ($parent === null || $parent->getChildren()->count() !== 5) {
                    throw new \RuntimeException('Lazy OneToMany relation failed');
                }

                $em->clear();
                $child = $em->find(BenchChild::class, 1);
                $parentName = $child?->getParent()?->getName();

                if ($parentName !== 'parent-1') {
                    throw new \RuntimeException('Lazy ManyToOne relation failed');
                }

                $latencies[] = hrtime(true) - $mark;
            }

            $seconds = (hrtime(true) - $start) / 1_000_000_000;
            $em->clear();
            emitResult(
                'orm_lazy_relation',
                $rounds,
                $seconds,
                $latencies,
                'ops=load rounds; 4 SQL/op (find parent, lazy OneToMany, find child, lazy ManyToOne proxy init); 20 parents x 5 children seeded',
            );
        });

        runScenario('orm_transaction_batch', function () use ($em, $connection, $driver, $quick): void {
            $em->clear();
            clearItemsRaw($connection, $driver);
            $count = $quick ? 40 : 200;
            $latencies = [];
            $start = hrtime(true);

            $em->transaction(function () use ($em, $count, &$latencies): void {
                for ($index = 0; $index < $count; $index++) {
                    $mark = hrtime(true);
                    $entity = new BenchItem('tx-' . $index, $index, true, 'batch');
                    $em->persist($entity);
                    $em->flush();
                    $latencies[] = hrtime(true) - $mark;

                    if ($entity->getId() === null) {
                        throw new \RuntimeException('Missing identifier inside transaction batch');
                    }
                }
            });

            $seconds = (hrtime(true) - $start) / 1_000_000_000;
            $em->clear();
            emitResult(
                'orm_transaction_batch',
                $count,
                $seconds,
                $latencies,
                'ops=entities; N persist+flush inside one EntityManager::transaction; 1 INSERT/op; one outer transaction',
            );
        });
    } finally {
        if ($schema !== null) {
            try {
                $schema->dropSchema();
            } catch (Throwable $error) {
                fwrite(STDERR, '[orm] sqlite drop schema failed: ' . $error->getMessage() . "\n");
            }
        }

        if ($connection !== null && !$connection->isClosed()) {
            try {
                $connection->close();
            } catch (Throwable $error) {
                fwrite(STDERR, '[orm] sqlite close failed: ' . $error->getMessage() . "\n");
            }
        }
    }
}

function networkDriverBenchmarks(
    string $label,
    string $driverClass,
    string $driverName,
    string $host,
    int $port,
    string $database,
    string $username,
    ?string $password,
    bool $quick,
    EventLoop $loop,
): void {
    $persistBenchmark = 'orm_' . $label . '_persist_flush';
    $findBenchmark = 'orm_' . $label . '_find_by_id';
    $updateBenchmark = 'orm_' . $label . '_update_flush';
    $connection = null;
    $schema = null;
    $emitted = [];

    try {
        $password ??= requiredEnv($label === 'postgres' ? 'POSTGRES_PASSWORD' : 'MYSQL_PASSWORD');

        $driver = new $driverClass();

        if (!$driver instanceof \Renesans\Database\DriverInterface) {
            throw new \RuntimeException('Invalid driver class');
        }

        $connection = $driver->connect(
            new ConnectionOptions(
                driver: $driverName,
                host: $host,
                port: $port,
                database: $database,
                username: $username,
                password: $password,
                options: [
                    'connect_timeout' => 2.6,
                    'request_timeout' => 3.6,
                    'sslmode' => 'disable',
                    ...($driverName === 'mysql' ? ['allow_public_key_retrieval' => true] : []),
                ],
            ),
            $loop,
        );
        $em = new EntityManager($connection);
        $schema = new SchemaTool($em, [BenchItem::class]);
        $schema->createSchema();
        $driverNorm = SqlHelper::normalizeDriver($connection->getDriverName());

        runScenario($persistBenchmark, function () use (
            $em,
            $connection,
            $driverNorm,
            $quick,
            $persistBenchmark,
            &$emitted,
        ): void {
            $em->clear();
            clearItemsRaw($connection, $driverNorm);
            $count = $quick ? 25 : 100;
            $entities = [];
            $start = hrtime(true);

            for ($index = 0; $index < $count; $index++) {
                $entity = new BenchItem('net-insert-' . $index, $index, ($index % 2) === 0, 'net');
                $em->persist($entity);
                $entities[] = $entity;
            }

            $em->flush();
            $seconds = (hrtime(true) - $start) / 1_000_000_000;

            if ($entities[0]->getId() === null) {
                throw new \RuntimeException('Missing generated identifier');
            }

            $em->clear();
            $emitted[$persistBenchmark] = true;
            emitResult(
                $persistBenchmark,
                $count,
                $seconds,
                [],
                'ops=entities; batch persist + single flush; 1 INSERT/op; ' . $driverNorm . ' server',
            );
        });

        if (!isset($emitted[$persistBenchmark])) {
            $emitted[$persistBenchmark] = true;
            emitSkipped($persistBenchmark, 'scenario failed before completion');
        }

        runScenario($findBenchmark, function () use (
            $em,
            $connection,
            $driverNorm,
            $quick,
            $findBenchmark,
            &$emitted,
        ): void {
            $ids = seedItemsRaw($connection, $driverNorm, 20);
            $iterations = $quick ? 25 : 100;
            $targetId = $ids[0];
            $em->clear();
            $warm = $em->find(BenchItem::class, $targetId);

            if ($warm === null) {
                throw new \RuntimeException('Warmup find returned null');
            }

            $em->clear();
            $latencies = [];
            $start = hrtime(true);

            for ($iteration = 0; $iteration < $iterations; $iteration++) {
                $em->clear();
                $mark = hrtime(true);
                $entity = $em->find(BenchItem::class, $targetId);
                $latencies[] = hrtime(true) - $mark;

                if ($entity === null) {
                    throw new \RuntimeException('Find returned null');
                }
            }

            $seconds = (hrtime(true) - $start) / 1_000_000_000;
            $em->clear();
            $emitted[$findBenchmark] = true;
            emitResult(
                $findBenchmark,
                $iterations,
                $seconds,
                $latencies,
                'ops=queries; clear+find per op; 1 SQL SELECT/op; ' . $driverNorm . ' server',
            );
        });

        if (!isset($emitted[$findBenchmark])) {
            $emitted[$findBenchmark] = true;
            emitSkipped($findBenchmark, 'scenario failed before completion');
        }

        runScenario($updateBenchmark, function () use (
            $em,
            $connection,
            $driverNorm,
            $quick,
            $updateBenchmark,
            &$emitted,
        ): void {
            $count = $quick ? 20 : 80;
            $ids = seedItemsRaw($connection, $driverNorm, $count);
            $em->clear();
            $latencies = [];
            $start = hrtime(true);

            for ($index = 0; $index < $count; $index++) {
                $em->clear();
                $mark = hrtime(true);
                $entity = $em->find(BenchItem::class, $ids[$index]);

                if ($entity === null) {
                    throw new \RuntimeException('Update target not found');
                }

                $entity->setValue($entity->getValue() + 1);
                $entity->setName('net-updated-' . $index);
                $em->flush();
                $latencies[] = hrtime(true) - $mark;
            }

            $seconds = (hrtime(true) - $start) / 1_000_000_000;
            $em->clear();
            $emitted[$updateBenchmark] = true;
            emitResult(
                $updateBenchmark,
                $count,
                $seconds,
                $latencies,
                'ops=updates; clear+find+mutate+flush per op; 1 SELECT + 1 UPDATE per op; ' . $driverNorm . ' server',
            );
        });

        if (!isset($emitted[$updateBenchmark])) {
            $emitted[$updateBenchmark] = true;
            emitSkipped($updateBenchmark, 'scenario failed before completion');
        }
    } catch (Throwable $error) {
        $reason = $error::class . ': ' . $error->getMessage();

        foreach ([$persistBenchmark, $findBenchmark, $updateBenchmark] as $benchmark) {
            if (!isset($emitted[$benchmark])) {
                $emitted[$benchmark] = true;
                emitSkipped($benchmark, $reason);
            }
        }
    } finally {
        if ($schema !== null) {
            try {
                $schema->dropSchema();
            } catch (Throwable $error) {
                fwrite(STDERR, '[orm] ' . $label . ' drop schema failed: ' . $error->getMessage() . "\n");
            }
        }

        if ($connection !== null) {
            try {
                if (!$connection->isClosed()) {
                    $connection->close();
                }
            } catch (Throwable $error) {
                fwrite(STDERR, '[orm] ' . $label . ' close failed: ' . $error->getMessage() . "\n");
            }
        }
    }
}

$quick = in_array('--quick', $argv ?? [], true);
$GLOBALS['benchQuick'] = $quick;
$tempPath = sys_get_temp_dir() . '/renesans-orm-bench-' . bin2hex(random_bytes(8)) . '.sqlite';
$loop = new EventLoop();
Loop::set($loop);

try {
    CoroutineRunner::run(function () use ($quick, $tempPath, $loop): void {
        metadataBenchmarks($quick);
        sqliteBenchmarks($quick, $tempPath, $loop);
        networkDriverBenchmarks(
            'postgres',
            PostgresDriver::class,
            'pgsql',
            envValue('POSTGRES_HOST', 'postgres'),
            (int) envValue('POSTGRES_PORT', '5432'),
            envValue('POSTGRES_DB', 'renesans'),
            envValue('POSTGRES_USER', 'renesans'),
            null,
            $quick,
            $loop,
        );
        networkDriverBenchmarks(
            'mysql',
            MysqlDriver::class,
            'mysql',
            envValue('MYSQL_HOST', 'mysql'),
            (int) envValue('MYSQL_PORT', '3306'),
            envValue('MYSQL_DATABASE', 'renesans'),
            envValue('MYSQL_USER', 'renesans'),
            null,
            $quick,
            $loop,
        );
    }, $loop);
} catch (Throwable $error) {
    fwrite(STDERR, '[orm] fatal: ' . $error::class . ': ' . $error->getMessage() . "\n");
    emitSkipped('orm_runner', $error::class . ': ' . $error->getMessage());
} finally {
    foreach ([$tempPath, $tempPath . '-wal', $tempPath . '-shm', $tempPath . '-journal'] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }

    try {
        Loop::reset();
    } catch (Throwable) {
    }
}
