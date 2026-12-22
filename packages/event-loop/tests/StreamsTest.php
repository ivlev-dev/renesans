<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\StreamWatcher;
use Time\Duration;

final class StreamsTest extends TestCase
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
    public function onReadableReceivesDataAndWatcher(): void
    {
        [$client, $server] = $this->createPair();
        $loop = new EventLoop();
        $received = '';
        $passedStream = null;
        $passedWatcher = null;
        $watcher = null;

        $watcher = $loop->onReadable($server, static function (mixed $stream, StreamWatcher $w) use (
            &$received,
            &$passedStream,
            &$passedWatcher,
        ): void {
            $passedStream = $stream;
            $passedWatcher = $w;
            $received .= \fread($stream, 1024);
            $w->cancel();
        });

        $this->assertSame($server, $watcher->getStream());
        $this->assertTrue($watcher->isReadable());
        $this->assertFalse($watcher->isWritable());
        $this->assertFalse($watcher->isOneShot());

        \fwrite($client, 'hello');
        $loop->run();

        $this->assertSame('hello', $received);
        $this->assertSame($server, $passedStream);
        $this->assertSame($watcher, $passedWatcher);
        $this->assertFalse($watcher->isActive());
    }

    #[Test]
    public function onWritableFires(): void
    {
        [, $server] = $this->createPair();
        $loop = new EventLoop();
        $fired = false;

        $watcher = $loop->onWritable($server, static function (mixed $stream, StreamWatcher $w) use (&$fired): void {
            $fired = true;
            $w->cancel();
        });

        $this->assertTrue($watcher->isWritable());
        $this->assertFalse($watcher->isReadable());
        $loop->run();

        $this->assertTrue($fired);
        $this->assertFalse($watcher->isActive());
    }

    #[Test]
    public function readableAndWritableOnSameStreamShareWatcher(): void
    {
        [$client, $server] = $this->createPair();
        $loop = new EventLoop();
        $readFired = false;
        $writeFired = false;

        $readWatcher = $loop->onReadable($server, static function (mixed $stream, StreamWatcher $w) use (&$readFired): void {
            $readFired = true;
            \fread($stream, 1024);
        });
        $writeWatcher = $loop->onWritable($server, static function (mixed $stream, StreamWatcher $w) use (&$writeFired): void {
            $writeFired = true;
            $w->cancel();
        });

        $this->assertSame($readWatcher, $writeWatcher);
        $this->assertTrue($readWatcher->isReadable());
        $this->assertTrue($readWatcher->isWritable());

        \fwrite($client, 'data');
        $loop->run();

        $this->assertTrue($readFired);
        $this->assertTrue($writeFired);
    }

    #[Test]
    public function onStreamRegistersBothCallbacks(): void
    {
        [$client, $server] = $this->createPair();
        $loop = new EventLoop();
        $events = [];

        $watcher = $loop->onStream(
            $server,
            static function (mixed $stream) use (&$events): void {
                $events[] = 'read';
                \fread($stream, 1024);
            },
            static function (mixed $stream, StreamWatcher $w) use (&$events): void {
                $events[] = 'write';
                $w->cancel();
            },
        );

        $this->assertTrue($watcher->isReadable());
        $this->assertTrue($watcher->isWritable());

        \fwrite($client, 'x');
        $loop->run();

        $this->assertContains('read', $events);
        $this->assertContains('write', $events);
    }

    #[Test]
    public function oneShotCancelsAfterFirstDispatch(): void
    {
        [$client, $server] = $this->createPair();
        $loop = new EventLoop();
        $calls = 0;

        $watcher = $loop->onReadable($server, static function (mixed $stream) use (&$calls): void {
            $calls++;
            \fread($stream, 1024);
        }, true);

        $this->assertTrue($watcher->isOneShot());

        \fwrite($client, 'a');
        $this->assertTrue($loop->runOnce());
        $this->assertSame(1, $calls);
        $this->assertFalse($watcher->isActive());
        $this->assertTrue($loop->isIdle());

        \fwrite($client, 'b');
        $this->assertFalse($loop->runOnce());
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function oneShotWithBothCallbacksCancelsAfterDispatch(): void
    {
        [, $server] = $this->createPair();
        $loop = new EventLoop();
        $writes = 0;

        $readWatcher = $loop->onReadable($server, static function (mixed $stream): void {
        });
        $watcher = $loop->onWritable($server, static function () use (&$writes): void {
            $writes++;
        }, true);

        $this->assertSame($readWatcher, $watcher);
        $this->assertTrue($watcher->isOneShot());

        $this->assertTrue($loop->runOnce());
        $this->assertSame(1, $writes);
        $this->assertFalse($watcher->isActive());
    }

    #[Test]
    public function cancelRemovesWatcher(): void
    {
        [, $server] = $this->createPair();
        $loop = new EventLoop();
        $called = false;

        $watcher = $loop->onReadable($server, static function () use (&$called): void {
            $called = true;
        });

        $this->assertFalse($loop->isIdle());
        $watcher->cancel();
        $watcher->cancel();
        $this->assertFalse($watcher->isActive());
        $this->assertTrue($loop->isIdle());
        $this->assertFalse($loop->runOnce());
        $this->assertFalse($called);
    }

    #[Test]
    public function duplicateReadableRegistrationThrows(): void
    {
        [, $server] = $this->createPair();
        $loop = new EventLoop();
        $loop->onReadable($server, static function (): void {
        });

        $this->expectException(\LogicException::class);
        $loop->onReadable($server, static function (): void {
        });
    }

    #[Test]
    public function duplicateWritableRegistrationThrows(): void
    {
        [, $server] = $this->createPair();
        $loop = new EventLoop();
        $loop->onWritable($server, static function (): void {
        });

        $this->expectException(\LogicException::class);
        $loop->onWritable($server, static function (): void {
        });
    }

    #[Test]
    public function onStreamOnWatchedStreamThrows(): void
    {
        [, $server] = $this->createPair();
        $loop = new EventLoop();
        $loop->onReadable($server, static function (): void {
        });

        $this->expectException(\LogicException::class);
        $loop->onStream($server, static function (): void {
        }, null);
    }

    #[Test]
    public function onStreamWithoutCallbacksThrows(): void
    {
        [, $server] = $this->createPair();
        $loop = new EventLoop();

        $this->expectException(\InvalidArgumentException::class);
        $loop->onStream($server, null, null);
    }

    #[Test]
    public function invalidStreamThrows(): void
    {
        $loop = new EventLoop();

        $this->expectException(\InvalidArgumentException::class);
        (new \ReflectionMethod($loop, 'onReadable'))->invoke($loop, 'not-a-stream', static function (): void {
        });
    }

    #[Test]
    public function closedStreamThrows(): void
    {
        [$client] = $this->createPair();
        \fclose($client);
        $loop = new EventLoop();

        $this->expectException(\InvalidArgumentException::class);
        $loop->onReadable($client, static function (): void {
        });
    }

    #[Test]
    public function closingWatchedStreamCancelsWatcher(): void
    {
        [, $server] = $this->createPair();
        $loop = new EventLoop();
        $called = false;

        $watcher = $loop->onReadable($server, static function () use (&$called): void {
            $called = true;
        });

        \fclose($server);

        $this->assertFalse($watcher->isActive());
        $this->assertTrue($loop->isIdle());
        $this->assertFalse($loop->runOnce(Duration::fromMilliseconds(10)));
        $this->assertFalse($called);
    }

    #[Test]
    public function closingPeerTriggersReadCallback(): void
    {
        [$client, $server] = $this->createPair();
        $loop = new EventLoop();
        $calls = 0;

        $watcher = $loop->onReadable($server, static function (mixed $stream, StreamWatcher $w) use (&$calls): void {
            $calls++;
            $chunk = \fread($stream, 1024);

            if ($chunk === '' || $chunk === false) {
                $w->cancel();
            }
        });

        \fwrite($client, 'data');
        \fclose($client);

        $loop->run();

        $this->assertGreaterThanOrEqual(1, $calls);
        $this->assertFalse($watcher->isActive());
    }

    #[Test]
    public function listeningSocketWatcherStaysActiveAcrossAccepts(): void
    {
        $errno = 0;
        $errstr = '';
        $server = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($server, $errstr ?? '');
        $this->streams[] = $server;
        $address = \stream_socket_get_name($server, false);
        $this->assertIsString($address);

        $loop = new EventLoop();
        $accepted = [];
        $watcher = $loop->onReadable($server, function (mixed $stream) use (&$accepted): void {
            while (($client = @\stream_socket_accept($stream, 0)) !== false) {
                $accepted[] = $client;
                $this->streams[] = $client;
            }
        });

        $errno = 0;
        $errstr = '';
        $first = \stream_socket_client("tcp://{$address}", $errno, $errstr, 2);
        $this->assertIsResource($first, $errstr ?? '');
        $this->streams[] = $first;

        $this->assertTrue($loop->runOnce(Duration::fromMilliseconds(200)));
        $this->assertTrue($watcher->isActive());
        $this->assertCount(1, $accepted);

        $errno = 0;
        $errstr = '';
        $second = \stream_socket_client("tcp://{$address}", $errno, $errstr, 2);
        $this->assertIsResource($second, $errstr ?? '');
        $this->streams[] = $second;

        $this->assertTrue($loop->runOnce(Duration::fromMilliseconds(200)));
        $this->assertTrue($watcher->isActive());
        $this->assertCount(2, $accepted);

        $watcher->cancel();
        $this->assertTrue($loop->isIdle());
    }
}
