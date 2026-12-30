<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\MongoDb\Bson\Binary;
use Renesans\MongoDb\Bson\DBPointer;
use Renesans\MongoDb\Bson\Decimal128;
use Renesans\MongoDb\Bson\Decoder;
use Renesans\MongoDb\Bson\Encoder;
use Renesans\MongoDb\Bson\JavaScript;
use Renesans\MongoDb\Bson\MaxKey;
use Renesans\MongoDb\Bson\MinKey;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\Bson\Symbol;
use Renesans\MongoDb\Exception\ConnectionException;
use Renesans\MongoDb\Exception\MongoException;
use Renesans\MongoDb\MongoClient;
use Renesans\MongoDb\MongoClientOptions;
use Renesans\MongoDb\Tests\Support\FakeMongoServer;
use Time\Duration;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/Support/FakeMongoServer.php';

final class HardeningTest extends TestCase
{
    private EventLoop $loop;

    /** @var list<FakeMongoServer> */
    private array $servers = [];

    /** @var list<MongoClient> */
    private array $clients = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->clients = [];

        foreach ($this->servers as $server) {
            $server->stop();
        }

        $this->servers = [];
        Loop::reset();
    }

    #[Test]
    public function bsonPreservesBinarySubtypeAndSupportsExtraTypes(): void
    {
        $binary = new Binary("\x01\x02\x03", 4);
        $decimal = new Decimal128(str_repeat('D', 16));
        $objectId = ObjectId::fromHex('507f1f77bcf86cd799439011');
        $document = [
            'binary' => $binary,
            'decimal' => $decimal,
            'min' => new MinKey(),
            'max' => new MaxKey(),
            'js' => new JavaScript('return 1'),
            'jsScoped' => new JavaScript('return x', ['x' => 1]),
            'symbol' => new Symbol('sym'),
            'pointer' => new DBPointer('db.col', $objectId),
        ];

        $encoded = Encoder::encodeDocument($document);
        $decoded = Decoder::decodeDocument($encoded);

        self::assertInstanceOf(Binary::class, $decoded['binary']);
        self::assertSame("\x01\x02\x03", $decoded['binary']->data);
        self::assertSame(4, $decoded['binary']->subtype);
        self::assertInstanceOf(Decimal128::class, $decoded['decimal']);
        self::assertSame(str_repeat('D', 16), $decoded['decimal']->value);
        self::assertInstanceOf(MinKey::class, $decoded['min']);
        self::assertInstanceOf(MaxKey::class, $decoded['max']);
        self::assertInstanceOf(JavaScript::class, $decoded['js']);
        self::assertSame('return 1', $decoded['js']->code);
        self::assertSame(['x' => 1], $decoded['jsScoped']->scope);
        self::assertInstanceOf(Symbol::class, $decoded['symbol']);
        self::assertSame('sym', $decoded['symbol']->value);
        self::assertInstanceOf(DBPointer::class, $decoded['pointer']);
        self::assertSame('db.col', $decoded['pointer']->namespace);
        self::assertTrue($objectId->equals($decoded['pointer']->id));
    }

    #[Test]
    public function bsonLimitsDepthAndDocumentSize(): void
    {
        $deep = ['value' => 1];

        for ($i = 0; $i < 101; $i++) {
            $deep = ['nested' => $deep];
        }

        try {
            Encoder::encodeDocument($deep);
            self::fail('Expected depth rejection');
        } catch (MongoException $error) {
            self::assertStringContainsString('depth', $error->getMessage());
        }

        $nested = ['a' => ['b' => 1]];

        for ($i = 0; $i < 101; $i++) {
            $nested = ['a' => $nested];
        }

        $bytes = '';
        $build = static function (array $document) use (&$build): string {
            $body = '';

            foreach ($document as $key => $value) {
                if (is_array($value)) {
                    $body .= "\x03" . $key . "\0" . $build($value);
                } else {
                    $body .= "\x10" . $key . "\0" . pack('V', $value & 0xFFFFFFFF);
                }
            }

            return pack('V', 5 + strlen($body)) . $body . "\0";
        };

        try {
            Decoder::decodeDocument($build($nested));
            self::fail('Expected decoder depth rejection');
        } catch (MongoException $error) {
            self::assertStringContainsString('depth', $error->getMessage());
        }

        try {
            Encoder::encodeDocument(['big' => str_repeat('x', 16_777_216)]);
            self::fail('Expected size rejection');
        } catch (MongoException $error) {
            self::assertStringContainsString('maximum size', $error->getMessage());
        }
    }

    #[Test]
    public function cursorFreesConsumedBatchesAndSupportsKillOnClose(): void
    {
        $log = sys_get_temp_dir() . '/renesans-fake-mongo-' . bin2hex(random_bytes(6)) . '.log';
        $server = $this->startServer([
            'log_file' => $log,
            'find_batches' => [
                'docs' => [
                    [['index' => 0], ['index' => 1]],
                    [['index' => 2], ['index' => 3]],
                    [['index' => 4]],
                ],
            ],
        ]);
        $client = $this->client($server);

        try {
            $this->runCoroutine(function () use ($client, $log): void {
                $collection = $client->selectCollection('testdb', 'docs');
                $cursor = $collection->find([], ['batchSize' => 2]);
                $seen = [];
                self::assertTrue($cursor->valid());
                $item = $cursor->current();
                self::assertIsArray($item);
                $seen[] = $item['index'] ?? null;
                $cursor->next();
                self::assertTrue($cursor->valid());
                $item = $cursor->current();
                self::assertIsArray($item);
                $seen[] = $item['index'] ?? null;
                $cursor->next();
                self::assertTrue($cursor->valid());
                $item = $cursor->current();
                self::assertIsArray($item);
                $seen[] = $item['index'] ?? null;

                $buffer = (new \ReflectionProperty($cursor, 'buffer'))->getValue($cursor);
                self::assertIsArray($buffer);
                self::assertCount(2, $buffer);

                try {
                    $cursor->rewind();
                    self::fail('Expected rewind rejection across batches');
                } catch (MongoException) {
                    $this->addToAssertionCount(1);
                }

                $cursor->close();
                self::assertTrue(str_contains((string) @file_get_contents($log), 'KILLCURSORS'));
                self::assertSame([0, 1, 2], $seen);
            });
        } finally {
            @unlink($log);
        }
    }

    #[Test]
    public function poolLimitsConnectionsAndAcquireTimeout(): void
    {
        $server = $this->startServer(['delay_ms' => 200]);
        $client = new MongoClient(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            tls: false,
            connectTimeout: 1.0,
            requestTimeout: 2.0,
            maxConnections: 1,
            acquireTimeout: 0.05,
        ), $this->loop);
        $this->clients[] = $client;

        [$first, $second] = $this->runCoroutine(function () use ($client): array {
            $first = async(static fn (): array => $client->command('admin', ['ping' => 1]));
            $second = async(static function () use ($client): array {
                delay(0.02);

                try {
                    $client->command('admin', ['ping' => 1]);
                    return ['ok' => false];
                } catch (ConnectionException $error) {
                    return ['ok' => false, 'message' => $error->getMessage()];
                }
            });

            return awaitAll([$first, $second]);
        });

        self::assertEquals(1, $first['ok'] ?? null);
        self::assertFalse($second['ok']);
        self::assertStringContainsString('Timed out waiting', (string) ($second['message'] ?? ''));
    }

    #[Test]
    public function insertManySplitsIntoBatches(): void
    {
        $log = sys_get_temp_dir() . '/renesans-fake-mongo-' . bin2hex(random_bytes(6)) . '.log';
        $server = $this->startServer(['log_file' => $log]);
        $client = $this->client($server);

        try {
            $documents = [];
            for ($i = 0; $i < 1001; $i++) {
                $documents[] = ['index' => $i];
            }

            $ids = $this->runCoroutine(static function () use ($client, $documents): array {
                return $client->selectCollection('testdb', 'items')->insertMany($documents);
            });

            self::assertCount(1001, $ids);
            $lines = file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $insertCommands = array_filter($lines, static fn (string $line): bool => $line === 'INSERT');
            self::assertGreaterThanOrEqual(2, count($insertCommands));
        } finally {
            @unlink($log);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function startServer(array $config): FakeMongoServer
    {
        $server = new FakeMongoServer($config);
        $this->servers[] = $server;

        return $server;
    }

    private function client(FakeMongoServer $server): MongoClient
    {
        $client = new MongoClient(new MongoClientOptions(
            host: '127.0.0.1',
            port: $server->port(),
            tls: false,
            connectTimeout: 1.0,
            requestTimeout: 2.0,
        ), $this->loop);
        $this->clients[] = $client;

        return $client;
    }

    private function runCoroutine(callable $callback, float $timeout = 5.0): mixed
    {
        $future = async($callback);
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                self::fail('MongoDB operation did not complete in time');
            }

            $this->loop->runOnce(Duration::fromNanoseconds(max(1, min(20_000_000, $deadline - $now))));
        }

        return $future->await();
    }
}

/**
 * @param list<Future<mixed>> $futures
 * @return list<mixed>
 */
function awaitAll(array $futures): array
{
    $loop = Loop::get();
    $deadline = hrtime(true) + 5_000_000_000;

    while (true) {
        $pending = false;

        foreach ($futures as $future) {
            if (!$future->isSettled()) {
                $pending = true;
                break;
            }
        }

        if (!$pending) {
            break;
        }

        if (hrtime(true) >= $deadline) {
            throw new \RuntimeException('Timed out awaiting futures');
        }

        $loop->runOnce(Duration::fromMilliseconds(2));
    }

    $results = [];

    foreach ($futures as $future) {
        $results[] = $future->await();
    }

    return $results;
}
