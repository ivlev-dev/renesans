<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Exception\UniqueConstraintViolationException;
use Renesans\Database\Mysql\Internal\Protocol;
use Renesans\Database\Mysql\MysqlDriver;
use Renesans\Database\Mysql\Tests\Support\FakeMysqlServer;
use Renesans\Coroutine\Future;
use Renesans\Database\PoolOptions;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/Support/FakeMysqlServer.php';

final class MysqlConnectionProtocolTest extends TestCase
{
    private EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    #[Test]
    public function reusesAndEvictsPreparedStatementsAndClosesThem(): void
    {
        $server = FakeMysqlServer::start($this->loop);

        try {
            $connection = $this->connect($server, ['statement_cache_size' => 2]);

            $this->runCoroutine(fn () => $connection->execute('SELECT ? AS a', [1]));
            $this->runCoroutine(fn () => $connection->execute('SELECT ? AS b', [2]));
            $this->runCoroutine(fn () => $connection->execute('SELECT ? AS a', [3]));
            $this->runCoroutine(fn () => $connection->execute('SELECT ? AS c', [4]));

            $this->pump(fn () => \count($server->closedStatements) >= 1);
            self::assertSame([2], $server->closedStatements);
            self::assertSame(
                ['SELECT ? AS a', 'SELECT ? AS b', 'SELECT ? AS c'],
                self::preparedSql($server->commands),
            );
            self::assertSame([1, 2, 1, 3], self::executedStatementIds($server->commands));
            self::assertSame(
                [
                    Protocol::COM_STMT_PREPARE,
                    Protocol::COM_STMT_EXECUTE,
                    Protocol::COM_STMT_PREPARE,
                    Protocol::COM_STMT_EXECUTE,
                    Protocol::COM_STMT_EXECUTE,
                    Protocol::COM_STMT_PREPARE,
                    Protocol::COM_STMT_CLOSE,
                    Protocol::COM_STMT_EXECUTE,
                ],
                self::commandTypes($server->commands),
            );

            $connection->close();
            $this->pump(fn () => \count($server->closedStatements) >= 3);
            self::assertSame([2, 1, 3], $server->closedStatements);
            self::assertContains(chr(Protocol::COM_QUIT), $server->commands);
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function closesEphemeralStatementsWhenCacheDisabled(): void
    {
        $server = FakeMysqlServer::start($this->loop);

        try {
            $connection = $this->connect($server, ['statement_cache_size' => 0]);

            $this->runCoroutine(fn () => $connection->execute('SELECT ? AS a', [1]));
            $this->runCoroutine(fn () => $connection->execute('SELECT ? AS a', [2]));

            $this->pump(fn () => \count($server->closedStatements) >= 2);
            self::assertSame([1, 2], self::executedStatementIds($server->commands));
            self::assertSame([1, 2], $server->closedStatements);
            self::assertSame(
                [
                    Protocol::COM_STMT_PREPARE,
                    Protocol::COM_STMT_EXECUTE,
                    Protocol::COM_STMT_CLOSE,
                    Protocol::COM_STMT_PREPARE,
                    Protocol::COM_STMT_EXECUTE,
                    Protocol::COM_STMT_CLOSE,
                ],
                self::commandTypes($server->commands),
            );

            $connection->close();
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function invalidatesStatementOnExecutionError(): void
    {
        $server = FakeMysqlServer::start($this->loop);

        try {
            $connection = $this->connect($server, ['statement_cache_size' => 8]);
            $this->runCoroutine(fn () => $connection->execute('SELECT ? AS a', [1]));

            $server->executeError = "\xFF" . \pack('v', 1062) . '#23000' . 'Duplicate entry';

            try {
                $this->runCoroutine(fn () => $connection->execute('SELECT ? AS a', [2]));
                self::fail('Expected UniqueConstraintViolationException');
            } catch (UniqueConstraintViolationException $exception) {
                self::assertStringContainsString('1062', $exception->getMessage());
            }

            $this->pump(fn () => \count($server->closedStatements) >= 1);
            self::assertSame([1], $server->closedStatements);

            $this->runCoroutine(fn () => $connection->execute('SELECT ? AS a', [3]));
            $this->pump(fn () => \count(self::executedStatementIds($server->commands)) >= 3);

            self::assertSame([1, 2], self::preparedStatementIds($server->commands));
            self::assertSame([1, 1, 2], self::executedStatementIds($server->commands));

            $connection->close();
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function closesConnectionOnProtocolErrorInResultset(): void
    {
        $server = FakeMysqlServer::start($this->loop);

        try {
            $connection = $this->connect($server);
            $server->queryResponsePackets = ["\x01", ''];

            try {
                $this->runCoroutine(static fn () => $connection->query('SELECT broken'));
                self::fail('Expected QueryException');
            } catch (QueryException $error) {
                self::assertSame(
                    'MySQL protocol error: Empty MySQL column definition packet',
                    $error->getMessage(),
                );
                self::assertSame('SELECT broken', $error->getSql());
                self::assertInstanceOf(\Throwable::class, $error->getPrevious());
            }

            self::assertTrue($connection->isClosed());

            try {
                $this->runCoroutine(static fn () => $connection->query('SELECT 1'));
                self::fail('Expected ConnectionException');
            } catch (ConnectionException) {
                self::addToAssertionCount(1);
            }
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function poolDiscardsConnectionAfterProtocolErrorInResultset(): void
    {
        $server = FakeMysqlServer::start($this->loop);
        $pool = new ConnectionPool(
            new MysqlDriver(),
            new ConnectionOptions(
                'mysql',
                '127.0.0.1',
                $server->port(),
                'database',
                'user',
                'password',
                [
                    'connect_timeout' => 2.0,
                    'request_timeout' => 2.0,
                ],
            ),
            new PoolOptions(maxConnections: 1, maxIdle: 1),
            $this->loop,
        );

        try {
            $server->queryResponsePackets = ["\x01", ''];

            try {
                $this->runCoroutine(static fn () => $pool->query('SELECT broken'));
                self::fail('Expected QueryException');
            } catch (QueryException $error) {
                self::assertStringContainsString('MySQL protocol error', $error->getMessage());
            }

            self::assertSame(
                ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => false],
                $pool->stats(),
            );
            self::assertSame(1, $server->acceptedClients);

            $result = $this->runCoroutine(static fn () => $pool->query('SELECT 1'));
            self::assertSame(1, $result->affectedRows());
            self::assertSame(2, $server->acceptedClients);
            self::assertSame(
                ['created' => 1, 'idle' => 1, 'active' => 0, 'waiting' => 0, 'closed' => false],
                $pool->stats(),
            );
        } finally {
            $pool->close();
            $server->close();
        }
    }

    #[Test]
    public function fallsBackToPlaintextWhenServerDoesNotAdvertiseTlsInPreferMode(): void
    {
        $server = FakeMysqlServer::start($this->loop);

        try {
            $connection = $this->connect($server, ['sslmode' => 'prefer']);
            $result = $this->runCoroutine(fn () => $connection->execute('SELECT ? AS a', [5]));

            self::assertSame(1, $result->affectedRows());
            self::assertSame(0, $server->sslRequests);
            self::assertContains(Protocol::COM_STMT_PREPARE, self::commandTypes($server->commands));
            $connection->close();
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function rejectsRequiredEncryptionWhenServerDoesNotAdvertiseTls(): void
    {
        $server = FakeMysqlServer::start($this->loop);

        try {
            $error = null;

            try {
                $this->connect($server, ['sslmode' => 'require']);
            } catch (ConnectionException $caught) {
                $error = $caught;
            }

            self::assertInstanceOf(ConnectionException::class, $error);
            self::assertStringContainsString('does not support TLS', $error->getMessage());
            self::assertStringContainsString('require', $error->getMessage());
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function sendsSslRequestWhenServerAdvertisesTls(): void
    {
        $server = FakeMysqlServer::start($this->loop, supportTls: true);

        try {
            $error = null;

            try {
                $this->connect($server, ['sslmode' => 'require', 'connect_timeout' => 0.25]);
            } catch (ConnectionException $caught) {
                $error = $caught;
            }

            self::assertInstanceOf(ConnectionException::class, $error);
            self::assertStringContainsString('TLS handshake timed out', $error->getMessage());
            $this->pump(fn () => $server->sslRequests >= 1, 0.5);
            self::assertSame(1, $server->sslRequests);
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function rejectsInvalidStatementCacheSizeBeforeConnecting(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('statement_cache_size');

        (new MysqlDriver())->connect(
            new ConnectionOptions(
                'mysql',
                host: '127.0.0.1',
                port: 1,
                options: ['statement_cache_size' => -1],
            ),
            $this->loop,
        );
    }

    #[Test]
    public function requestTimeoutClosesDirectConnectionAndPreventsDesync(): void
    {
        $server = FakeMysqlServer::start($this->loop);
        $server->responseDelay = 0.1;

        try {
            $connection = $this->connect($server, ['request_timeout' => 0.02]);

            try {
                $this->runCoroutine(static fn () => $connection->query('SELECT 1'));
                self::fail('Expected timeout');
            } catch (ConnectionException $error) {
                self::assertStringContainsString('timed out', $error->getMessage());
            }

            self::assertTrue($connection->isClosed());

            try {
                $this->runCoroutine(static fn () => $connection->query('SELECT 2'));
                self::fail('Expected closed connection');
            } catch (ConnectionException) {
                $this->addToAssertionCount(1);
            }
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function rejectsInvalidTimeoutOptions(): void
    {
        foreach ([
            ['connect_timeout' => 'abc'],
            ['connect_timeout' => 0],
            ['connect_timeout' => -1],
            ['request_timeout' => 'slow'],
            ['request_timeout' => 0],
            ['request_timeout' => INF],
        ] as $bad) {
            try {
                (new MysqlDriver())->connect(
                    new ConnectionOptions(
                        'mysql',
                        host: '127.0.0.1',
                        port: 1,
                        options: $bad,
                    ),
                    $this->loop,
                );
                self::fail('Expected timeout validation error for ' . \json_encode($bad));
            } catch (ConnectionException $error) {
                self::assertStringContainsString('timeout', $error->getMessage());
            }
        }
    }

    #[Test]
    public function rejectsSequenceMismatchAndClosesConnection(): void
    {
        $server = FakeMysqlServer::start($this->loop);
        $server->overrideResponseSequence = 5;

        try {
            $connection = $this->connect($server);

            try {
                $this->runCoroutine(static fn () => $connection->query('SELECT 1'));
                self::fail('Expected sequence mismatch');
            } catch (QueryException $error) {
                self::assertStringContainsString('sequence mismatch', $error->getMessage());
            }

            self::assertTrue($connection->isClosed());
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function rejectsFullAuthenticationOverPlaintextWithoutOptIn(): void
    {
        $server = FakeMysqlServer::start($this->loop);
        $server->authPlugin = 'caching_sha2_password';
        $server->fullAuthRequired = true;

        try {
            try {
                $this->connect($server);
                self::fail('Expected plaintext full auth rejection');
            } catch (ConnectionException $error) {
                self::assertStringContainsString('requires TLS or allow_public_key_retrieval', $error->getMessage());
            }
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function doesNotTreatLargeFieldStartingWithFeAsTerminatorUnderDeprecateEof(): void
    {
        $server = FakeMysqlServer::start($this->loop);
        $server->deprecateEof = true;

        try {
            $connection = $this->connect($server);
            $method = new \ReflectionMethod($connection, 'isResultTerminator');
            $rowLike = "\xFE" . str_repeat("\x01", 20);

            self::assertFalse($method->invoke($connection, $rowLike));
            self::assertTrue($method->invoke($connection, "\xFE\x00\x00" . pack('vv', 2, 0)));
        } finally {
            $server->close();
        }
    }

    #[Test]
    public function isolatesDirectTransactionBetweenCoroutines(): void
    {
        $server = FakeMysqlServer::start($this->loop);

        try {
            $connection = $this->connect($server);
            $first = async(static function () use ($connection): void {
                $connection->beginTransaction();
                delay(0.05);
                $connection->commit();
            });
            $second = async(static function () use ($connection): mixed {
                delay(0.01);

                return $connection->query('SELECT 1');
            });
            $deadline = \hrtime(true) + 2_000_000_000;

            while (!$first->isSettled() || !$second->isSettled()) {
                if (\hrtime(true) >= $deadline) {
                    self::fail('Coroutines did not finish in time');
                }

                $this->loop->runOnce(Duration::fromMilliseconds(2));
            }

            $first->await();
            self::assertInstanceOf(\Renesans\Database\Result::class, $second->await());
            $sqls = \array_map(
                static fn (string $payload): string => \substr($payload, 1),
                $server->commands,
            );
            self::assertSame(['BEGIN', 'COMMIT', 'SELECT 1'], $sqls);
        } finally {
            $server->close();
        }
    }

    /**
     * @param array<string, mixed> $extraOptions
     */
    private function connect(FakeMysqlServer $server, array $extraOptions = []): ConnectionInterface
    {
        $options = new ConnectionOptions(
            'mysql',
            '127.0.0.1',
            $server->port(),
            'database',
            'user',
            'password',
            $extraOptions + [
                'connect_timeout' => 2.0,
                'request_timeout' => 2.0,
            ],
        );

        $connection = (new MysqlDriver())->connect($options, $this->loop);
        self::assertInstanceOf(ConnectionInterface::class, $connection);

        return $connection;
    }

    private function runCoroutine(callable $callback): mixed
    {
        return CoroutineRunner::run($callback, $this->loop);
    }

    private function pump(callable $condition, float $timeout = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$condition()) {
            if (\hrtime(true) >= $deadline) {
                self::fail('Condition was not met in time');
            }

            $this->loop->runOnce(Duration::fromMilliseconds(2));
        }
    }

    /**
     * @param list<string> $commands
     * @return list<int>
     */
    private static function commandTypes(array $commands): array
    {
        return \array_map(
            static fn (string $payload): int => $payload === '' ? -1 : \ord($payload[0]),
            $commands,
        );
    }

    /**
     * @param list<string> $commands
     * @return list<string>
     */
    private static function preparedSql(array $commands): array
    {
        $result = [];

        foreach ($commands as $payload) {
            if ($payload !== '' && \ord($payload[0]) === Protocol::COM_STMT_PREPARE) {
                $result[] = \substr($payload, 1);
            }
        }

        return $result;
    }

    /**
     * @param list<string> $commands
     * @return list<int>
     */
    private static function preparedStatementIds(array $commands): array
    {
        $result = [];

        foreach ($commands as $payload) {
            if ($payload !== '' && \ord($payload[0]) === Protocol::COM_STMT_PREPARE) {
                $result[] = \count($result) + 1;
            }
        }

        return $result;
    }

    /**
     * @param list<string> $commands
     * @return list<int>
     */
    private static function executedStatementIds(array $commands): array
    {
        $result = [];

        foreach ($commands as $payload) {
            if ($payload !== '' && \ord($payload[0]) === Protocol::COM_STMT_EXECUTE) {
                $unpacked = \unpack('Vid', $payload, 1);
                self::assertIsArray($unpacked);
                $result[] = $unpacked['id'];
            }
        }

        return $result;
    }
}
