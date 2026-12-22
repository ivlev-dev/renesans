<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\awaitWritable;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/CoroutineTestCase.php';

final class StreamTest extends CoroutineTestCase
{
    /** @var list<resource> */
    private array $streams = [];

    protected function tearDown(): void
    {
        foreach ($this->streams as $stream) {
            if (\is_resource($stream)) {
                \fclose($stream);
            }
        }

        $this->streams = [];
        parent::tearDown();
    }

    /**
     * @return array{resource, resource}
     */
    private function createPair(): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $this->streams[] = $pair[0];
        $this->streams[] = $pair[1];

        return [$pair[0], $pair[1]];
    }

    #[Test]
    public function awaitReadableWakesWhenAnotherCoroutineWrites(): void
    {
        [$client, $server] = $this->createPair();

        async(static function () use ($client): void {
            delay(0.005);
            \fwrite($client, 'hello');
        });

        $reader = async(static function () use ($server): string {
            awaitReadable($server);
            return (string) \fread($server, 1024);
        });

        $this->runLoop(0.5);

        $this->assertSame('hello', await($reader));
        $this->assertLoopIdle();
    }

    #[Test]
    public function awaitReadableTokenCancelRemovesWatcher(): void
    {
        [, $server] = $this->createPair();
        $source = new CancellationSource();

        $reader = async(static function () use ($server, $source): void {
            awaitReadable($server, $source->getToken());
        });
        async(static function () use ($source): void {
            delay(0.005);
            $source->cancel();
        });

        $this->runLoop(0.5);

        $this->assertTrue($reader->isRejected());
        $this->assertLoopIdle();

        try {
            await($reader);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function awaitReadableCoroutineCancelRemovesWatcher(): void
    {
        [, $server] = $this->createPair();
        $coroutine = Coroutine::create(static function () use ($server): void {
            awaitReadable($server);
        });

        async(static function () use ($coroutine): void {
            delay(0.005);
            $coroutine->cancel();
        });

        $this->runLoop(0.5);

        $this->assertTrue($coroutine->isTerminated());
        $this->assertTrue($coroutine->getFuture()->isRejected());
        $this->assertLoopIdle();

        try {
            await($coroutine->getFuture());
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function awaitWritableReturnsImmediatelyOnWritableSocket(): void
    {
        [$client, $server] = $this->createPair();

        $writer = async(static function () use ($client): int {
            awaitWritable($client);
            return (int) \fwrite($client, 'data');
        });

        $this->runLoop(0.5);

        $this->assertSame(4, await($writer));
        $this->assertSame('data', \fread($server, 1024));
        $this->assertLoopIdle();
    }

    #[Test]
    public function awaitWritableTokenCancelRemovesWatcher(): void
    {
        [$client] = $this->createPair();
        \stream_set_blocking($client, false);
        $chunk = \str_repeat('x', 65_536);

        for ($i = 0; $i < 10_000; $i++) {
            $written = @\fwrite($client, $chunk);

            if ($written === 0 || $written === false) {
                break;
            }
        }

        $source = new CancellationSource();

        $writer = async(static function () use ($client, $source): void {
            awaitWritable($client, $source->getToken());
        });
        async(static function () use ($source): void {
            delay(0.005);
            $source->cancel();
        });

        $this->runLoop(0.5);

        $this->assertTrue($writer->isRejected());
        $this->assertLoopIdle();

        try {
            await($writer);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function awaitReadableOutsideCoroutineThrowsLogicException(): void
    {
        [, $server] = $this->createPair();

        $this->expectException(\LogicException::class);
        awaitReadable($server);
    }

    #[Test]
    public function awaitReadableInvalidStreamThrowsInvalidArgumentException(): void
    {
        $future = async(static function (): void {
            awaitReadable('not-a-stream');
        });
        $this->runLoop();

        $this->assertTrue($future->isRejected());

        try {
            await($future);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLoopIdle();
    }
}
