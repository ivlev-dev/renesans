<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\PoolOptions;
use Renesans\Database\Sqlite\Internal\Protocol;
use Renesans\Database\Sqlite\Internal\ProtocolException;
use Renesans\Database\Sqlite\SqliteConnection;
use Renesans\Database\Sqlite\SqliteDriver;

require_once __DIR__ . '/SqliteTestCase.php';

final class SqliteConnectionProtocolTest extends SqliteTestCase
{
    #[Test]
    public function protocolErrorClosesConnectionAndTerminatesWorker(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();
            $pid = $this->workerPid($connection);
            $this->assertTrue(\posix_kill($pid, 0));
            $resources = $this->injectWorkerOutput($connection, \pack('N', 0));

            try {
                try {
                    $connection->query('SELECT 1');
                    $this->fail('Expected ConnectionException');
                } catch (ConnectionException $error) {
                    $this->assertSame('Invalid frame length: 0', $error->getMessage());
                    $this->assertInstanceOf(ProtocolException::class, $error->getPrevious());
                }

                $this->assertTrue($connection->isClosed());
                $this->assertFalse(\posix_kill($pid, 0));

                try {
                    $connection->query('SELECT 1');
                    $this->fail('Expected ConnectionException');
                } catch (ConnectionException $error) {
                    $this->assertSame('SQLite connection is closed', $error->getMessage());
                }

                $connection->close();
                $this->assertTrue($connection->isClosed());
            } finally {
                $this->closeInjectedResources($resources);
            }
        });
    }

    #[Test]
    public function responseIdMismatchClosesConnectionAndTerminatesWorker(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();
            $pid = $this->workerPid($connection);
            $nextId = $this->nextRequestId($connection) + 1;
            $frame = Protocol::encode([
                'id' => $nextId + 1,
                'ok' => true,
                'rows' => [],
            ]);
            $resources = $this->injectWorkerOutput($connection, $frame);

            try {
                try {
                    $connection->query('SELECT 1');
                    $this->fail('Expected ConnectionException');
                } catch (ConnectionException $error) {
                    $this->assertSame('SQLite worker response id mismatch', $error->getMessage());
                }

                $this->assertTrue($connection->isClosed());
                $this->assertFalse(\posix_kill($pid, 0));

                try {
                    $connection->execute('SELECT 1');
                    $this->fail('Expected ConnectionException');
                } catch (ConnectionException $error) {
                    $this->assertSame('SQLite connection is closed', $error->getMessage());
                }
            } finally {
                $this->closeInjectedResources($resources);
            }
        });
    }

    #[Test]
    public function invalidRowsPayloadClosesConnectionAndTerminatesWorker(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();
            $pid = $this->workerPid($connection);
            $nextId = $this->nextRequestId($connection) + 1;
            $frame = Protocol::encode([
                'id' => $nextId,
                'ok' => true,
                'rows' => 'corrupt',
            ]);
            $resources = $this->injectWorkerOutput($connection, $frame);

            try {
                try {
                    $connection->query('SELECT 1');
                    $this->fail('Expected ConnectionException');
                } catch (ConnectionException $error) {
                    $this->assertSame('Invalid rows payload from SQLite worker', $error->getMessage());
                }

                $this->assertTrue($connection->isClosed());
                $this->assertFalse(\posix_kill($pid, 0));

                try {
                    $connection->query('SELECT 1');
                    $this->fail('Expected ConnectionException');
                } catch (ConnectionException $error) {
                    $this->assertSame('SQLite connection is closed', $error->getMessage());
                }
            } finally {
                $this->closeInjectedResources($resources);
            }
        });
    }

    #[Test]
    public function poolDiscardsConnectionAfterProtocolError(): void
    {
        $pool = new ConnectionPool(
            new SqliteDriver(),
            new ConnectionOptions(driver: 'sqlite', database: ':memory:'),
            new PoolOptions(maxConnections: 1, maxIdle: 1),
            $this->loop,
        );

        try {
            $this->runCoroutine(function () use ($pool): void {
                $this->assertSame(1, $pool->query('SELECT 1 AS value')->scalar());
                $connection = $this->poolIdleConnection($pool);
                $pid = $this->workerPid($connection);
                $resources = $this->injectWorkerOutput($connection, \pack('N', 0));

                try {
                    try {
                        $pool->query('SELECT 1');
                        $this->fail('Expected ConnectionException');
                    } catch (ConnectionException $error) {
                        $this->assertSame('Invalid frame length: 0', $error->getMessage());
                    }

                    $this->assertTrue($connection->isClosed());
                    $this->assertFalse(\posix_kill($pid, 0));
                    $this->assertSame(
                        ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => false],
                        $pool->stats(),
                    );

                    $this->assertSame(1, $pool->query('SELECT 1 AS value')->scalar());
                    $this->assertSame(
                        ['created' => 1, 'idle' => 1, 'active' => 0, 'waiting' => 0, 'closed' => false],
                        $pool->stats(),
                    );
                } finally {
                    $this->closeInjectedResources($resources);
                }
            });
        } finally {
            $pool->close();
        }
    }

    private function poolIdleConnection(ConnectionPool $pool): SqliteConnection
    {
        $property = new \ReflectionProperty(ConnectionPool::class, 'idle');
        $idle = $property->getValue($pool);
        $this->assertInstanceOf(\SplDoublyLinkedList::class, $idle);
        $entry = $idle->bottom();
        $this->assertIsArray($entry);
        $connection = $entry['connection'] ?? null;
        $this->assertInstanceOf(SqliteConnection::class, $connection);

        return $connection;
    }

    private function workerPid(SqliteConnection $connection): int
    {
        $property = new \ReflectionProperty(SqliteConnection::class, 'process');
        $process = $property->getValue($connection);
        $this->assertIsResource($process);
        $status = \proc_get_status($process);
        $this->assertTrue($status['running']);
        $pid = $status['pid'];
        $this->assertGreaterThan(0, $pid);

        return $pid;
    }

    private function nextRequestId(SqliteConnection $connection): int
    {
        $property = new \ReflectionProperty(SqliteConnection::class, 'nextRequestId');
        $value = $property->getValue($connection);
        $this->assertIsInt($value);

        return $value;
    }

    /**
     * @return array{original: resource, reader: resource, peer: resource}
     */
    private function injectWorkerOutput(SqliteConnection $connection, string $bytes): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $reader = $pair[0] ?? null;
        $peer = $pair[1] ?? null;
        $this->assertIsResource($reader);
        $this->assertIsResource($peer);
        \stream_set_blocking($reader, false);
        $written = \fwrite($peer, $bytes);
        $this->assertSame(\strlen($bytes), $written);

        $property = new \ReflectionProperty(SqliteConnection::class, 'stdout');
        $original = $property->getValue($connection);
        $this->assertIsResource($original);
        $property->setValue($connection, $reader);

        return ['original' => $original, 'reader' => $reader, 'peer' => $peer];
    }

    /**
     * @param array{original: resource, reader: resource, peer: resource} $resources
     */
    private function closeInjectedResources(array $resources): void
    {
        foreach ([$resources['original'], $resources['reader'], $resources['peer']] as $resource) {
            if (\is_resource($resource)) {
                \fclose($resource);
            }
        }
    }
}
