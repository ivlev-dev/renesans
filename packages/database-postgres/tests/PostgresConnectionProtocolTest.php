<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Postgres\Internal\Protocol;
use Renesans\Database\Postgres\PostgresConnection;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class PostgresConnectionProtocolTest extends TestCase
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
    public function reusesNamedPreparedStatementsAndEvictsLruEntries(): void
    {
        [$connection, $server] = $this->openConnection(2);
        $sqlA = 'SELECT ?::int AS v';
        $sqlB = 'SELECT ?::int AS v, 2 AS w';
        $sqlC = 'SELECT ?::int AS v, 3 AS w';

        $this->prewrite($server, self::selectResponse('1'));
        $result = $this->runCoroutine(fn () => $connection->query($sqlA, [1]));
        self::assertSame([['v' => 1]], $result->rows());

        $first = self::parseMessages($this->drain($server));
        self::assertSame(['P', 'B', 'D', 'E', 'S'], \array_column($first, 'type'));
        self::assertSame('renesans_stmt_1', self::parseMessageName($first[0]['payload']));
        self::assertSame('', self::parseBindPortal($first[1]['payload']));
        self::assertSame('renesans_stmt_1', self::parseBindStatement($first[1]['payload']));

        $this->prewrite($server, self::selectResponse('2', false));
        $result = $this->runCoroutine(fn () => $connection->query($sqlA, [2]));
        self::assertSame([['v' => 2]], $result->rows());

        $reused = self::parseMessages($this->drain($server));
        self::assertSame(['B', 'D', 'E', 'S'], \array_column($reused, 'type'));
        self::assertSame('renesans_stmt_1', self::parseBindStatement($reused[0]['payload']));

        $this->prewrite($server, self::selectResponse('7'));
        $this->runCoroutine(fn () => $connection->query($sqlB, [7]));
        $second = self::parseMessages($this->drain($server));
        self::assertSame(['P', 'B', 'D', 'E', 'S'], \array_column($second, 'type'));
        self::assertSame('renesans_stmt_2', self::parseMessageName($second[0]['payload']));

        $this->prewrite($server, self::selectResponse('9'));
        $this->runCoroutine(fn () => $connection->query($sqlA, [9]));
        $touched = self::parseMessages($this->drain($server));
        self::assertSame(['B', 'D', 'E', 'S'], \array_column($touched, 'type'));
        self::assertSame('renesans_stmt_1', self::parseBindStatement($touched[0]['payload']));

        $this->prewrite($server, self::selectResponse('10'));
        $this->runCoroutine(fn () => $connection->query($sqlC, [10]));
        $evicted = self::parseMessages($this->drain($server));
        self::assertSame(['C', 'P', 'B', 'D', 'E', 'S'], \array_column($evicted, 'type'));
        self::assertSame("Srenesans_stmt_2\0", $evicted[0]['payload']);
        self::assertSame('renesans_stmt_3', self::parseMessageName($evicted[1]['payload']));

        $connection->close();
        $closed = self::parseMessages($this->drain($server));
        self::assertSame(['C', 'C', 'X'], \array_column($closed, 'type'));
        self::assertSame("Srenesans_stmt_1\0", $closed[0]['payload']);
        self::assertSame("Srenesans_stmt_3\0", $closed[1]['payload']);
    }

    #[Test]
    public function fallsBackToUnnamedStatementsWhenCacheDisabled(): void
    {
        [$connection, $server] = $this->openConnection(0);
        $sql = 'SELECT ?::int AS v';

        for ($i = 1; $i <= 2; $i++) {
            $this->prewrite($server, self::selectResponse((string) $i));
            $result = $this->runCoroutine(fn () => $connection->query($sql, [$i]));
            self::assertSame([['v' => $i]], $result->rows());

            $messages = self::parseMessages($this->drain($server));
            self::assertSame(['P', 'B', 'D', 'E', 'S'], \array_column($messages, 'type'));
            self::assertSame('', self::parseMessageName($messages[0]['payload']));
            self::assertSame('', self::parseBindStatement($messages[1]['payload']));
        }

        $connection->close();
        $closed = self::parseMessages($this->drain($server));
        self::assertSame(['X'], \array_column($closed, 'type'));
    }

    #[Test]
    public function closesEvictedStatementAndRetriesCachedPlanChange(): void
    {
        [$connection, $server] = $this->openConnection(8);
        $sql = 'SELECT ?::int AS v';

        $this->prewrite($server, self::selectResponse('1'));
        $this->runCoroutine(fn () => $connection->query($sql, [1]));
        self::parseMessages($this->drain($server));

        $error = Protocol::buildMessage('E', 'SERROR' . "\0" . 'C0A000' . "\0"
            . 'Mcached plan must not change result type' . "\0" . "\0")
            . Protocol::buildMessage('Z', 'I');
        $cleanup = Protocol::buildMessage('3', '') . Protocol::buildMessage('Z', 'I');
        $this->prewrite($server, $error . $cleanup . self::selectResponse('5', true));

        $result = $this->runCoroutine(fn () => $connection->query($sql, [5]));
        self::assertSame([['v' => 5]], $result->rows());

        $messages = self::parseMessages($this->drain($server));
        self::assertSame(
            ['B', 'D', 'E', 'S', 'C', 'S', 'P', 'B', 'D', 'E', 'S'],
            \array_column($messages, 'type'),
        );
        self::assertSame('renesans_stmt_1', self::parseBindStatement($messages[0]['payload']));
        self::assertSame("Srenesans_stmt_1\0", $messages[4]['payload']);
        self::assertSame('renesans_stmt_2', self::parseMessageName($messages[6]['payload']));
    }

    #[Test]
    public function dropsFailedParseFromCache(): void
    {
        [$connection, $server] = $this->openConnection(8);
        $sql = 'SELECT ?::broken';

        $this->prewrite(
            $server,
            Protocol::buildMessage('E', 'SERROR' . "\0" . 'C42601' . "\0"
                . 'Msyntax error' . "\0" . "\0")
            . Protocol::buildMessage('Z', 'I'),
        );

        try {
            $this->runCoroutine(fn () => $connection->query($sql, [1]));
            self::fail('Expected QueryException');
        } catch (QueryException $exception) {
            self::assertStringContainsString('SQLSTATE 42601', $exception->getMessage());
        }

        $failed = self::parseMessages($this->drain($server));
        self::assertSame(['P', 'B', 'D', 'E', 'S'], \array_column($failed, 'type'));

        $this->prewrite($server, self::selectResponse('3'));
        $result = $this->runCoroutine(fn () => $connection->query($sql, [3]));
        self::assertSame([['v' => 3]], $result->rows());

        $retried = self::parseMessages($this->drain($server));
        self::assertSame(['P', 'B', 'D', 'E', 'S'], \array_column($retried, 'type'));
        self::assertSame('renesans_stmt_2', self::parseMessageName($retried[0]['payload']));
    }

    #[Test]
    public function preservesDuplicateColumnNames(): void
    {
        [$connection, $server] = $this->openConnection(8);
        $rowDescription = \pack('n', 2);

        foreach (['a', 'a'] as $name) {
            $rowDescription .= $name . "\0" . \pack('N', 0) . \pack('n', 0) . \pack('N', 23)
                . \pack('n', 4) . \pack('N', 0xFFFFFFFF) . \pack('n', 0);
        }

        $dataRow = \pack('n', 2) . \pack('N', 1) . '1' . \pack('N', 1) . '2';
        $response = Protocol::buildMessage('T', $rowDescription)
            . Protocol::buildMessage('D', $dataRow)
            . Protocol::buildMessage('C', "SELECT 2\0")
            . Protocol::buildMessage('Z', 'I');
        $this->prewrite($server, $response);

        $result = $this->runCoroutine(fn () => $connection->query('SELECT 1 AS a, 2 AS a'));
        self::assertSame([['a' => 1, 'a__2' => 2]], $result->rows());
        $connection->close();
    }

    #[Test]
    public function isolatesDirectTransactionBetweenCoroutines(): void
    {
        [$connection, $server] = $this->openConnection(8);
        $this->prewrite(
            $server,
            Protocol::buildMessage('C', "BEGIN\0")
            . Protocol::buildMessage('Z', 'T')
            . Protocol::buildMessage('C', "ROLLBACK\0")
            . Protocol::buildMessage('Z', 'I')
            . self::selectResponse('42'),
        );

        $first = async(static function () use ($connection): void {
            $connection->beginTransaction();
            delay(0.05);
            $connection->rollBack();
        });
        $second = async(static function () use ($connection): array {
            delay(0.01);

            return $connection->query('SELECT 42 AS v')->rows();
        });

        $deadline = \hrtime(true) + 2_000_000_000;

        while (!$first->isSettled() || !$second->isSettled()) {
            if (\hrtime(true) >= $deadline) {
                self::fail('Coroutines did not finish in time');
            }

            $this->loop->runOnce(Duration::fromMilliseconds(2));
        }

        $first->await();
        self::assertSame([['v' => 42]], $second->await());
        $connection->close();
    }

    /**
     * @return array{0: PostgresConnection, 1: mixed}
     */
    private function openConnection(int $statementCacheSize): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);

        if (\is_array($pair) !== true) {
            self::fail('Unable to create socket pair');
        }

        [$client, $server] = $pair;
        \stream_set_blocking($client, false);
        \stream_set_blocking($server, false);

        $startupResponses = Protocol::buildMessage('R', \pack('N', 0))
            . Protocol::buildMessage('Z', 'I');
        \fwrite($server, $startupResponses);

        $connection = $this->runCoroutine(fn () => PostgresConnection::open(
            $client,
            $this->loop,
            'user',
            'password',
            'database',
            'test',
            5.0,
            $statementCacheSize,
        ));
        $startupRequest = $this->drain($server);
        self::assertNotSame('', $startupRequest);
        self::assertStringContainsString("user\0user\0", $startupRequest);

        return [$connection, $server];
    }

    private function prewrite(mixed $stream, string $data): void
    {
        \fwrite($stream, $data);
    }

    private function drain(mixed $stream): string
    {
        $data = '';

        while (true) {
            $chunk = @\fread($stream, 65536);

            if ($chunk === false || $chunk === '') {
                return $data;
            }

            $data .= $chunk;
        }
    }

    private static function selectResponse(string $value, bool $includeParseComplete = true): string
    {
        $response = '';

        if ($includeParseComplete) {
            $response .= Protocol::buildMessage('1', '');
        }

        $response .= Protocol::buildMessage('2', '');
        $rowDescription = \pack('n', 1)
            . "v\0"
            . \pack('N', 0)
            . \pack('n', 0)
            . \pack('N', 23)
            . \pack('n', 4)
            . \pack('N', 0xFFFFFFFF)
            . \pack('n', 0);
        $response .= Protocol::buildMessage('T', $rowDescription);

        $dataRow = \pack('n', 1) . \pack('N', \strlen($value)) . $value;
        $response .= Protocol::buildMessage('D', $dataRow);
        $response .= Protocol::buildMessage('C', "SELECT 1\0");
        $response .= Protocol::buildMessage('Z', 'I');

        return $response;
    }

    /**
     * @return list<array{type: string, payload: string}>
     */
    private static function parseMessages(string $wire): array
    {
        $messages = [];
        $offset = 0;
        $length = \strlen($wire);

        while ($offset + 5 <= $length) {
            $type = $wire[$offset];
            $unpacked = \unpack('Nlen', $wire, $offset + 1);
            self::assertIsArray($unpacked);
            $messageLength = $unpacked['len'];
            self::assertGreaterThanOrEqual(4, $messageLength);
            self::assertLessThanOrEqual($length - $offset - 1, $messageLength);
            $messages[] = [
                'type' => $type,
                'payload' => \substr($wire, $offset + 5, $messageLength - 4),
            ];
            $offset += 1 + $messageLength;
        }

        self::assertSame($length, $offset, 'Trailing incomplete protocol message');

        return $messages;
    }

    private static function parseMessageName(string $payload): string
    {
        $end = \strpos($payload, "\0");
        self::assertNotFalse($end);

        return \substr($payload, 0, $end);
    }

    private static function parseBindPortal(string $payload): string
    {
        $first = \strpos($payload, "\0");
        self::assertNotFalse($first);

        return \substr($payload, 0, $first);
    }

    private static function parseBindStatement(string $payload): string
    {
        $first = \strpos($payload, "\0");
        self::assertNotFalse($first);
        $second = \strpos($payload, "\0", $first + 1);
        self::assertNotFalse($second);

        return \substr($payload, $first + 1, $second - $first - 1);
    }

    private function runCoroutine(callable $callback): mixed
    {
        $future = async($callback);
        self::assertInstanceOf(Future::class, $future);
        $deadline = \hrtime(true) + 3_000_000_000;

        while (!$future->isSettled()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                self::fail('Coroutine did not finish in time');
            }

            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, \min(20_000_000, $deadline - $now))));
        }

        return $future->await();
    }
}
