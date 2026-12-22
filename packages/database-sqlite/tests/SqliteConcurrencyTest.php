<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\DeadlockException;
use Renesans\Database\Sqlite\SqliteConnection;
use Renesans\Database\Sqlite\SqliteDriver;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

require_once __DIR__ . '/SqliteTestCase.php';

final class SqliteConcurrencyTest extends SqliteTestCase
{
    #[Test]
    public function eventLoopContinuesRunningTimersWhileQueryIsInFlight(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $ticks = 0;
            $timer = $this->loop->repeat(0.002, static function () use (&$ticks): void {
                $ticks++;
            });

            try {
                $result = $db->query(
                    'WITH RECURSIVE cnt(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM cnt WHERE x < 400000) '
                    . 'SELECT COUNT(*) AS total FROM cnt',
                );
                $this->assertSame(400000, $result->scalar());
            } finally {
                $timer->cancel();
            }

            $this->assertGreaterThan(0, $ticks);
        });
    }

    #[Test]
    public function twoConnectionsRunConcurrentlyAgainstSameFile(): void
    {
        $path = $this->createTempDatabasePath();

        $this->runCoroutine(function () use ($path): void {
            $setup = $this->connect($path);
            $setup->execute('CREATE TABLE counter (id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL)');

            $first = $this->connect($path);
            $second = $this->connect($path);

            $worker = static function (SqliteConnection $connection, string $source): void {
                $connection->transaction(static function (SqliteConnection $db) use ($source): void {
                    for ($i = 0; $i < 10; $i++) {
                        $db->execute('INSERT INTO counter (source) VALUES (?)', [$source . '-' . $i]);
                    }
                });
            };

            $futures = [
                async(static function () use ($worker, $first): void {
                    $worker($first, 'a');
                }),
                async(static function () use ($worker, $second): void {
                    $worker($second, 'b');
                }),
            ];
            await(all($futures));

            $total = (int) $setup->query('SELECT COUNT(*) FROM counter')->scalar();
            $this->assertSame(20, $total);
            $this->assertSame(10, (int) $setup->query(
                "SELECT COUNT(*) FROM counter WHERE source LIKE 'a-%'",
            )->scalar());
            $this->assertSame(10, (int) $setup->query(
                "SELECT COUNT(*) FROM counter WHERE source LIKE 'b-%'",
            )->scalar());
        });
    }

    #[Test]
    public function requestsOnSingleConnectionAreSerialized(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();

            $worker = static function (SqliteConnection $connection, int $base): void {
                for ($i = 0; $i < 8; $i++) {
                    $value = $base + $i;
                    $result = $connection->query('SELECT ? AS value', [$value]);
                    if ($result->scalar() !== $value) {
                        throw new \RuntimeException('Serialized response mismatch');
                    }
                }
            };

            await(all([
                async(static function () use ($worker, $db): void {
                    $worker($db, 100);
                }),
                async(static function () use ($worker, $db): void {
                    $worker($db, 200);
                }),
                async(static function () use ($worker, $db): void {
                    $worker($db, 300);
                }),
            ]));
        });
    }

    #[Test]
    public function lockedDatabaseMapsToDeadlockException(): void
    {
        $path = $this->createTempDatabasePath();

        $this->runCoroutine(function () use ($path): void {
            $first = $this->connect($path, ['busy_timeout' => 0]);
            $first->execute('CREATE TABLE locked (id INTEGER PRIMARY KEY, value TEXT)');
            $second = $this->connect($path, ['busy_timeout' => 0]);

            $first->beginTransaction();
            $first->execute('INSERT INTO locked (value) VALUES (?)', ['holder']);

            try {
                $second->execute('INSERT INTO locked (value) VALUES (?)', ['blocked']);
                $this->fail('Expected DeadlockException');
            } catch (DeadlockException $error) {
                $this->assertStringContainsString('locked', \strtolower($error->getMessage()));
            }

            $first->rollBack();
            $second->execute('INSERT INTO locked (value) VALUES (?)', ['after-release']);
            $this->assertSame(1, (int) $second->query('SELECT COUNT(*) FROM locked')->scalar());
        });
    }

    #[Test]
    public function slowQueryTimesOutWithoutBlockingLoop(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect(':memory:', ['request_timeout' => 0.05]);
            $ticks = 0;
            $timer = $this->loop->repeat(0.005, static function () use (&$ticks): void {
                $ticks++;
            });

            try {
                $db->query(
                    'WITH RECURSIVE cnt(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM cnt WHERE x < 100000000) '
                    . 'SELECT COUNT(*) FROM cnt',
                );
                $this->fail('Expected ConnectionException');
            } catch (ConnectionException $error) {
                $this->assertStringContainsString('timed out', \strtolower($error->getMessage()));
            } finally {
                $timer->cancel();
                $db->close();
            }

            $this->assertTrue($db->isClosed());
            $this->assertGreaterThan(0, $ticks);
        });
    }

    #[Test]
    public function closeTerminatesWorkerProcess(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $this->assertSame(1, $db->query('SELECT 1')->scalar());
            $pid = $this->workerPid($db);
            $this->assertTrue(\posix_kill($pid, 0));

            $db->close();

            $this->assertFalse(\posix_kill($pid, 0));
        });
    }

    #[Test]
    public function destructorTerminatesWorkerProcess(): void
    {
        $this->runCoroutine(function (): void {
            $driver = new SqliteDriver();
            $connection = $driver->connect(new ConnectionOptions(driver: 'sqlite'), $this->loop);
            $this->assertInstanceOf(SqliteConnection::class, $connection);
            $this->assertSame(1, $connection->query('SELECT 1')->scalar());
            $pid = $this->workerPid($connection);
            $this->assertTrue(\posix_kill($pid, 0));

            unset($connection);
            \gc_collect_cycles();

            $this->assertFalse(\posix_kill($pid, 0));
        });
    }

    #[Test]
    public function workerStartupFailureRaisesConnectionException(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect(':memory:', ['journal_mode' => 'INVALID']);

            try {
                $db->query('SELECT 1');
                $this->fail('Expected ConnectionException');
            } catch (ConnectionException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    private function workerPid(SqliteConnection $connection): int
    {
        $property = new \ReflectionProperty(SqliteConnection::class, 'process');
        $process = $property->getValue($connection);
        $this->assertIsResource($process);
        $status = \proc_get_status($process);
        $pid = $status['pid'];
        $this->assertGreaterThan(0, $pid);

        return $pid;
    }
}
