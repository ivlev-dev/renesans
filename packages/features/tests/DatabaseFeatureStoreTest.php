<?php

declare(strict_types=1);

namespace Renesans\Features\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Result;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureStoreException;
use Renesans\Features\Internal\FeatureFlagJson;
use Renesans\Features\Store\DatabaseFeatureStore;
use Renesans\Features\Tests\Support\RecordingConnection;
use Renesans\Features\Tests\Support\RuntimeTestCase;
use Throwable;

final class DatabaseFeatureStoreTest extends RuntimeTestCase
{
    /**
     * @var list<ConnectionInterface>
     */
    private array $connections = [];

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            try {
                if (!$connection->isClosed()) {
                    $this->runCoroutine(static fn () => $connection->close(), 2.0);
                }
            } catch (Throwable) {
                try {
                    if (!$connection->isClosed()) {
                        $connection->close();
                    }
                } catch (Throwable) {
                }
            }
        }
        $this->connections = [];

        parent::tearDown();
    }

    private function sqlite(): ConnectionInterface
    {
        $connection = (new SqliteDriver())->connect(
            new ConnectionOptions(driver: 'sqlite', database: ':memory:'),
            $this->loop,
        );
        $this->connections[] = $connection;

        return $connection;
    }

    #[Test]
    public function itPersistsFlagsInSqliteWithSchemaSerializationAndSafeSql(): void
    {
        $connection = $this->sqlite();

        $this->runCoroutine(function () use ($connection): void {
            $now = 1000.75;
            $clock = static function () use (&$now): float {
                return $now;
            };
            $store = new DatabaseFeatureStore($connection, 'features', 0.0, $clock);

            $store->ensureSchema();
            self::assertSame([], $store->all());
            self::assertNull($store->get('checkout-v2'));

            $flag = new FeatureFlag(
                'checkout-v2',
                true,
                'Новый checkout',
                25,
                ['control' => 40, 'new' => 60],
                ['alice@example.com'],
                ['bob@example.com'],
            );
            $store->set($flag);
            self::assertEquals($flag, $store->get('checkout-v2'));
            self::assertEquals(['checkout-v2' => $flag], $store->all());

            $row = $connection->query('SELECT * FROM features WHERE name = ?', ['checkout-v2'])->first();
            self::assertNotNull($row);
            self::assertSame('checkout-v2', $row['name']);
            self::assertSame(1, (int) $row['enabled']);
            self::assertSame(1000, (int) $row['updated_at']);
            self::assertIsString($row['config']);
            $config = json_decode($row['config'], true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($config);
            self::assertArrayNotHasKey('name', $config);
            self::assertArrayNotHasKey('enabled', $config);
            self::assertSame('Новый checkout', $config['description']);
            self::assertSame(25, $config['rolloutPercentage']);

            $now = 1005.9;
            $updated = new FeatureFlag('checkout-v2', false, null, 0, [], [], ['bob@example.com']);
            $store->set($updated);
            self::assertEquals($updated, $store->get('checkout-v2'));
            $row = $connection->query('SELECT * FROM features WHERE name = ?', ['checkout-v2'])->first();
            self::assertNotNull($row);
            self::assertSame(0, (int) $row['enabled']);
            self::assertSame(1005, (int) $row['updated_at']);

            $weird = new FeatureFlag("weird' OR '1'='1", true, "quotes ' and \\");
            $store->set($weird);
            self::assertEquals($weird, $store->get($weird->name));
            self::assertCount(2, $store->all());

            $store->delete('checkout-v2');
            self::assertNull($store->get('checkout-v2'));
            self::assertEquals([$weird->name => $weird], $store->all());
            $store->delete('missing');
            $rows = $connection->query('SELECT name FROM features ORDER BY name')->rows();
            self::assertSame([['name' => $weird->name]], $rows);
        });
    }

    #[Test]
    public function itCachesReadsWithTtlAndInvalidatesOnMutations(): void
    {
        $connection = $this->sqlite();

        $this->runCoroutine(function () use ($connection): void {
            $now = 100.0;
            $clock = static function () use (&$now): float {
                return $now;
            };
            $store = new DatabaseFeatureStore($connection, 'features', 10.0, $clock);
            $store->ensureSchema();
            self::assertTrue($store->cacheEnabled());

            $store->set(new FeatureFlag('alpha', true, 'A'));
            $alpha = $this->flag($store, 'alpha');
            self::assertSame('A', $alpha->description);

            $connection->execute(
                'UPDATE features SET config = ? WHERE name = ?',
                [FeatureFlagJson::encodeConfig(new FeatureFlag('alpha', true, 'External')), 'alpha'],
            );
            $alpha = $this->flag($store, 'alpha');
            self::assertSame('A', $alpha->description);

            self::assertNull($store->get('beta'));
            $connection->execute(
                'INSERT INTO features (name, enabled, config, updated_at) VALUES (?, ?, ?, ?)',
                ['beta', 1, FeatureFlagJson::encodeConfig(new FeatureFlag('beta', true, 'B')), 100],
            );
            self::assertNull($store->get('beta'));

            $store->set(new FeatureFlag('gamma', false));
            self::assertSame('External', $this->flag($store, 'alpha')->description);
            self::assertSame('B', $this->flag($store, 'beta')->description);

            $store->set(new FeatureFlag('alpha', true, 'Fresh'));
            $alpha = $this->flag($store, 'alpha');
            self::assertSame('Fresh', $alpha->description);

            $connection->execute(
                'UPDATE features SET config = ? WHERE name = ?',
                [FeatureFlagJson::encodeConfig(new FeatureFlag('alpha', true, 'External2')), 'alpha'],
            );
            $alpha = $this->flag($store, 'alpha');
            self::assertSame('Fresh', $alpha->description);

            $all = $store->all();
            self::assertCount(3, $all);
            self::assertSame('External2', $all['alpha']->description);
            self::assertArrayHasKey('gamma', $all);

            $connection->execute(
                'UPDATE features SET config = ? WHERE name = ?',
                [FeatureFlagJson::encodeConfig(new FeatureFlag('alpha', true, 'External3')), 'alpha'],
            );
            self::assertSame('External2', $this->flag($store, 'alpha')->description);
            self::assertSame('External2', $store->all()['alpha']->description);

            $now = 110.1;
            self::assertSame('External3', $this->flag($store, 'alpha')->description);

            $store->invalidateCache();
            self::assertSame('External3', $this->flag($store, 'alpha')->description);

            $uncached = new DatabaseFeatureStore($connection, 'features', 0.0);
            self::assertFalse($uncached->cacheEnabled());
            self::assertSame('External3', $this->flag($uncached, 'alpha')->description);
            $connection->execute(
                'UPDATE features SET config = ? WHERE name = ?',
                [FeatureFlagJson::encodeConfig(new FeatureFlag('alpha', true, 'External4')), 'alpha'],
            );
            self::assertSame('External4', $this->flag($uncached, 'alpha')->description);

            $uncached->set(new FeatureFlag('delta', true));
            self::assertNotNull($uncached->get('delta'));
            $uncached->delete('delta');
            self::assertNull($uncached->get('delta'));
        });
    }

    #[Test]
    public function itRejectsInvalidConfigurationAndCorruptRows(): void
    {
        $sqlite = new RecordingConnection('sqlite');
        $cases = [
            static fn () => new DatabaseFeatureStore($sqlite, ''),
            static fn () => new DatabaseFeatureStore($sqlite, '1bad'),
            static fn () => new DatabaseFeatureStore($sqlite, 'bad-name'),
            static fn () => new DatabaseFeatureStore($sqlite, 'features; DROP TABLE x'),
            static fn () => new DatabaseFeatureStore($sqlite, 'features', -0.1),
            static fn () => new DatabaseFeatureStore($sqlite, 'features', INF),
            static fn () => new DatabaseFeatureStore($sqlite, 'features', NAN),
            static fn () => new DatabaseFeatureStore(new RecordingConnection('oracle')),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected invalid database store configuration to fail');
            } catch (FeatureStoreException) {
                self::addToAssertionCount(1);
            }
        }

        $connection = $this->sqlite();

        $this->runCoroutine(function () use ($connection): void {
            $store = new DatabaseFeatureStore($connection, 'features', 0.0);
            $store->ensureSchema();

            $connection->execute(
                'INSERT INTO features (name, enabled, config, updated_at) VALUES (?, ?, ?, ?)',
                ['broken', 1, '{bad', 100],
            );

            try {
                $store->get('broken');
                self::fail('Corrupt config must fail');
            } catch (FeatureStoreException $error) {
                self::assertStringContainsString('JSON', $error->getMessage());
            }

            try {
                $store->all();
                self::fail('Corrupt row must fail while listing');
            } catch (FeatureStoreException) {
                self::addToAssertionCount(1);
            }

            $connection->execute('DELETE FROM features WHERE name = ?', ['broken']);
            $connection->execute(
                'INSERT INTO features (name, enabled, config, updated_at) VALUES (?, ?, ?, ?)',
                ['bad-bool', 'maybe', FeatureFlagJson::encodeConfig(new FeatureFlag('bad-bool')), 100],
            );

            try {
                $store->get('bad-bool');
                self::fail('Invalid enabled flag must fail');
            } catch (FeatureStoreException $error) {
                self::assertStringContainsString('enabled', $error->getMessage());
            }
        });
    }

    #[Test]
    public function itBuildsDialectSpecificSqlAndExecutesParameterizedStatements(): void
    {
        $flag = new FeatureFlag('checkout', true, 'Checkout', 25, ['a' => 100]);
        $name = "unsafe'; DROP TABLE features; --";

        foreach (['sqlite' => 'ON CONFLICT', 'pgsql' => 'ON CONFLICT', 'mysql' => 'ON DUPLICATE KEY UPDATE'] as $driver => $upsert) {
            $connection = new RecordingConnection($driver);
            $store = new DatabaseFeatureStore($connection, 'features', 0.0, static fn (): float => 1234.9);

            $schema = $store->schemaSql();
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS', $schema);
            self::assertStringContainsString('VARCHAR(255)', $schema);
            self::assertStringContainsString('PRIMARY KEY', $schema);

            if ($driver === 'mysql') {
                self::assertStringContainsString('`features`', $schema);
                self::assertStringContainsString('ENGINE=InnoDB', $schema);
            } else {
                self::assertStringContainsString('"features"', $schema);
            }

            $store->ensureSchema();
            self::assertCount(1, $connection->executions);
            self::assertSame($schema, $connection->executions[0]['sql']);
            self::assertSame([], $connection->executions[0]['params']);

            $store->set($flag);
            self::assertCount(2, $connection->executions);
            $upsertSql = $connection->executions[1]['sql'];
            self::assertStringContainsString($upsert, $upsertSql);
            self::assertSame(['checkout', 1, FeatureFlagJson::encodeConfig($flag), 1234], $connection->executions[1]['params']);
            self::assertStringNotContainsString('checkout', $upsertSql);

            $store->set(new FeatureFlag($name, false));
            $unsafeSql = $connection->executions[2]['sql'];
            self::assertStringNotContainsString('unsafe', $unsafeSql);
            self::assertSame($name, $connection->executions[2]['params'][0]);
            self::assertSame(0, $connection->executions[2]['params'][1]);

            $store->delete($name);
            $deleteSql = $connection->executions[3]['sql'];
            self::assertStringContainsString('DELETE FROM', $deleteSql);
            self::assertStringContainsString('WHERE', $deleteSql);
            self::assertStringNotContainsString('unsafe', $deleteSql);
            self::assertSame([$name], $connection->executions[3]['params']);
        }

        self::assertStringContainsString('`custom_flags`', (new DatabaseFeatureStore(new RecordingConnection('sqlite'), 'custom_flags'))->schemaSql('mysql'));
    }

    private function flag(DatabaseFeatureStore $store, string $name): FeatureFlag
    {
        $flag = $store->get($name);
        self::assertNotNull($flag);

        return $flag;
    }

    #[Test]
    public function itDecodesBooleanColumnsFromDifferentDrivers(): void
    {
        $connection = new RecordingConnection('pgsql');
        $flag = new FeatureFlag('bool-flag', true, 'Boolean');
        $connection->queueQuery(
            new Result([['name' => 'bool-flag', 'enabled' => 't', 'config' => FeatureFlagJson::encodeConfig($flag)]]),
            new Result([['name' => 'bool-flag', 'enabled' => 'f', 'config' => FeatureFlagJson::encodeConfig($flag)]]),
            new Result([['name' => 'bool-flag', 'enabled' => true, 'config' => FeatureFlagJson::encodeConfig($flag)]]),
        );
        $store = new DatabaseFeatureStore($connection, 'features', 0.0);

        self::assertTrue($this->flag($store, 'bool-flag')->enabled);
        self::assertFalse($this->flag($store, 'bool-flag')->enabled);
        self::assertTrue($this->flag($store, 'bool-flag')->enabled);
        self::assertSame('features', $store->tableName());
        self::assertSame($connection, $store->connection());
        self::assertCount(3, $connection->queries);
        self::assertStringContainsString('WHERE "name" = ?', $connection->queries[0]['sql']);
        self::assertSame(['bool-flag'], $connection->queries[0]['params']);
    }

    #[Test]
    public function itPersistsFlagsInPostgresWhenAvailable(): void
    {
        $this->exerciseServerDriver('pgsql');
    }

    #[Test]
    public function itPersistsFlagsInMysqlWhenAvailable(): void
    {
        $this->exerciseServerDriver('mysql');
    }

    private function exerciseServerDriver(string $driver): void
    {
        $class = match ($driver) {
            'pgsql' => 'Renesans\\Database\\Postgres\\PostgresDriver',
            'mysql' => 'Renesans\\Database\\Mysql\\MysqlDriver',
            default => null,
        };

        if ($class === null || !class_exists($class)) {
            self::markTestSkipped("Driver class for {$driver} is not available");
        }

        $options = new ConnectionOptions(
            $driver,
            $this->env($driver === 'pgsql' ? 'POSTGRES_HOST' : 'MYSQL_HOST', $driver === 'pgsql' ? 'postgres' : 'mysql'),
            (int) $this->env($driver === 'pgsql' ? 'POSTGRES_PORT' : 'MYSQL_PORT', $driver === 'pgsql' ? '5432' : '3306'),
            $this->env($driver === 'pgsql' ? 'POSTGRES_DB' : 'MYSQL_DATABASE', 'renesans'),
            $this->env($driver === 'pgsql' ? 'POSTGRES_USER' : 'MYSQL_USER', 'renesans'),
            $this->env($driver === 'pgsql' ? 'POSTGRES_PASSWORD' : 'MYSQL_PASSWORD', 'renesans'),
            [
                'connect_timeout' => 2.0,
                'request_timeout' => 3.0,
                'allow_public_key_retrieval' => $driver === 'mysql',
            ],
        );

        try {
            $connection = $this->runCoroutine(static function () use ($class, $options): ?ConnectionInterface {
                try {
                    $instance = new $class();

                    return $instance->connect($options);
                } catch (ConnectionException) {
                    return null;
                }
            }, 5.0);
        } catch (Throwable) {
            self::markTestSkipped("Database server for {$driver} is not available");
        }

        if (!$connection instanceof ConnectionInterface) {
            self::markTestSkipped("Database server for {$driver} is not available");
        }

        $this->connections[] = $connection;
        $table = 'features_it_' . bin2hex(random_bytes(4));
        $quotedTable = $driver === 'mysql' ? '`' . $table . '`' : '"' . $table . '"';

        try {
            $this->runCoroutine(function () use ($connection, $table): void {
                $this->exerciseStoreOnConnection($connection, $table);
            });
        } finally {
            try {
                $this->runCoroutine(static fn (): mixed => $connection->execute('DROP TABLE IF EXISTS ' . $quotedTable));
            } catch (Throwable) {
            }
        }
    }

    private function exerciseStoreOnConnection(ConnectionInterface $connection, string $table): void
    {
        $store = new DatabaseFeatureStore($connection, $table, 0.0);
        $store->ensureSchema();
        $store->ensureSchema();

        self::assertSame([], $store->all());
        $flag = new FeatureFlag(
            'integration-flag',
            true,
            'Integration',
            30,
            ['a' => 50, 'b' => 50],
            ['alice'],
            ['bob'],
        );

        $store->set($flag);
        self::assertEquals($flag, $store->get($flag->name));
        self::assertEquals([$flag->name => $flag], $store->all());

        $updated = new FeatureFlag('integration-flag', false, null, 0, [], [], ['alice']);
        $store->set($updated);
        self::assertEquals($updated, $store->get($flag->name));

        $store->set(new FeatureFlag('second-flag', true));
        self::assertCount(2, $store->all());

        $store->delete($flag->name);
        self::assertNull($store->get($flag->name));
        self::assertNull($store->get('integration-flag'));
        $store->delete('missing');
    }

    private function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }
}
