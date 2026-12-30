<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebSocket\Exception\ConnectionClosedException;
use Renesans\WebSocket\Exception\MessageTooBigException;
use Renesans\WebSocket\Exception\ProtocolException;
use Renesans\WebSocket\Exception\TimeoutException;
use Renesans\WebSocket\Internal\FrameCodec;
use Renesans\WebSocket\Internal\Frame;
use Renesans\WebSocket\Message;
use Renesans\WebSocket\Opcode;
use Renesans\WebSocket\Tests\Support\ScriptedTransport;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketOptions;

require_once __DIR__ . '/Support/ScriptedTransport.php';

final class ConnectionUnitTest extends TestCase
{
    #[Test]
    public function clientReassemblesFragmentedMessageAndAnswersPing(): void
    {
        $initial = FrameCodec::encode(Opcode::Text, 'Hel', false)
            . FrameCodec::encode(Opcode::Ping, 'p')
            . FrameCodec::encode(Opcode::Continuation, 'lo', true);
        $transport = new ScriptedTransport([$initial]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $message = $connection->receive(0.5);

        $this->assertNotNull($message);
        $this->assertTrue($message->isText());
        $this->assertSame('Hello', $message->payload);

        $written = $transport->writtenFrames(true);
        $this->assertCount(1, $written);
        $this->assertSame(Opcode::Pong, $written[0]->opcode);
        $this->assertSame('p', $written[0]->payload);
        $this->assertFalse($transport->closed);
    }

    #[Test]
    public function clientReassemblesFragmentedBinaryAcrossTransportChunks(): void
    {
        $first = FrameCodec::encode(Opcode::Binary, "ab\0", false);
        $second = FrameCodec::encode(Opcode::Continuation, "\xFFcd", true);
        $transport = new ScriptedTransport([
            \substr($first, 0, 3),
            \substr($first, 3),
            \substr($second, 0, 2),
            \substr($second, 2),
        ]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $message = $connection->receive(0.5);

        $this->assertNotNull($message);
        $this->assertTrue($message->isBinary());
        $this->assertSame("ab\0\xFFcd", $message->payload);
    }

    #[Test]
    public function autoPongDisabledIgnoresPing(): void
    {
        $initial = FrameCodec::encode(Opcode::Ping, 'p')
            . FrameCodec::encode(Opcode::Text, 'after');
        $transport = new ScriptedTransport([$initial]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions(autoPong: false));

        $message = $connection->receive(0.5);

        $this->assertNotNull($message);
        $this->assertSame('after', $message->payload);
        $this->assertSame([], $transport->writtenFrames(true));
    }

    #[Test]
    public function serverReassemblesMaskedBinaryAndIgnoresPong(): void
    {
        $initial = FrameCodec::encode(Opcode::Pong, 'pong', true, true)
            . FrameCodec::encode(Opcode::Binary, 'ab', false, true)
            . FrameCodec::encode(Opcode::Continuation, 'cd', true, true);
        $transport = new ScriptedTransport([$initial]);
        $connection = new WebSocketConnection($transport, false, new WebSocketOptions());

        $message = $connection->receive(0.5);

        $this->assertNotNull($message);
        $this->assertSame(Opcode::Binary, $message->opcode);
        $this->assertSame('abcd', $message->payload);
        $this->assertSame('127.0.0.1:9999', $connection->getRemoteAddress());
        $this->assertNull($connection->getRequest());
        $this->assertNull($connection->getSubprotocol());
    }

    #[Test]
    public function receiveTimeoutKeepsBufferedPartialFrame(): void
    {
        $wire = FrameCodec::encode(Opcode::Text, 'later');
        $transport = new ScriptedTransport([\substr($wire, 0, 2)]);
        $transport->throwTimeoutOnEmpty = true;
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $this->assertThrows(TimeoutException::class, static fn () => $connection->receive(0.05));
        $this->assertFalse($connection->isClosed());
        $this->assertFalse($transport->closed);

        $transport->push(\substr($wire, 2));
        $message = $connection->receive(0.5);
        $this->assertNotNull($message);
        $this->assertSame('later', $message->payload);
    }

    #[Test]
    public function eofReturnsNullWithoutException(): void
    {
        $transport = new ScriptedTransport([]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $this->assertNull($connection->receive(0.5));
        $this->assertTrue($connection->isClosed());
        $this->assertTrue($transport->closed);
    }

    #[Test]
    public function serverRejectsUnmaskedClientFrameAndSendsClose1002(): void
    {
        $transport = new ScriptedTransport([FrameCodec::encode(Opcode::Text, 'bad', true, false)]);
        $connection = new WebSocketConnection($transport, false, new WebSocketOptions());

        $error = $this->assertThrows(ProtocolException::class, static fn () => $connection->receive(0.5));
        $this->assertSame(1002, $error->getCloseCode());
        $this->assertTrue($connection->isClosed());

        $frames = $transport->writtenFrames(false);
        $this->assertCount(1, $frames);
        $this->assertSame(Opcode::Close, $frames[0]->opcode);
        $this->assertSame(1002, self::closeCode($frames[0]->payload));
    }

    #[Test]
    public function clientRejectsMaskedServerFrameAndSendsMaskedClose1002(): void
    {
        $transport = new ScriptedTransport([FrameCodec::encode(Opcode::Text, 'bad', true, true)]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $error = $this->assertThrows(ProtocolException::class, static fn () => $connection->receive(0.5));
        $this->assertSame(1002, $error->getCloseCode());

        $frames = $transport->writtenFrames(true);
        $this->assertCount(1, $frames);
        $this->assertSame(Opcode::Close, $frames[0]->opcode);
        $this->assertSame(1002, self::closeCode($frames[0]->payload));
    }

    #[Test]
    public function invalidUtf8TextAndCloseReasonSendClose1007(): void
    {
        $transport = new ScriptedTransport([FrameCodec::encode(Opcode::Text, "\xFF\xFE")]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $error = $this->assertThrows(ProtocolException::class, static fn () => $connection->receive(0.5));
        $this->assertSame(1007, $error->getCloseCode());
        $this->assertSame(1007, self::closeCode($transport->writtenFrames(true)[0]->payload));

        $transport = new ScriptedTransport([FrameCodec::encode(Opcode::Close, \pack('n', 1000) . "\xFF")]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $error = $this->assertThrows(ProtocolException::class, static fn () => $connection->receive(0.5));
        $this->assertSame(1007, $error->getCloseCode());
        $this->assertSame(1007, self::closeCode($transport->writtenFrames(true)[0]->payload));
    }

    #[Test]
    public function invalidCloseCodeAndMalformedCloseSendClose1002(): void
    {
        foreach ([\pack('n', 1005), \pack('n', 1006), \pack('n', 1015), \pack('n', 999), "\x01"] as $payload) {
            $transport = new ScriptedTransport([FrameCodec::encode(Opcode::Close, $payload)]);
            $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

            $error = $this->assertThrows(ProtocolException::class, static fn () => $connection->receive(0.5));
            $this->assertSame(1002, $error->getCloseCode());
            $this->assertSame(1002, self::closeCode($transport->writtenFrames(true)[0]->payload));
        }
    }

    #[Test]
    public function receivingCloseRepliesAndReturnsNull(): void
    {
        $closePayload = \pack('n', 1000) . 'bye';
        $transport = new ScriptedTransport([FrameCodec::encode(Opcode::Close, $closePayload)]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $this->assertNull($connection->receive(0.5));
        $this->assertTrue($connection->isClosed());
        $this->assertTrue($transport->closed);

        $frames = $transport->writtenFrames(true);
        $this->assertCount(1, $frames);
        $this->assertSame(Opcode::Close, $frames[0]->opcode);
        $this->assertSame($closePayload, $frames[0]->payload);
    }

    #[Test]
    public function receivingCloseWithoutStatusRepliesWithEmptyClose(): void
    {
        $transport = new ScriptedTransport([FrameCodec::encode(Opcode::Close, '', true, true)]);
        $connection = new WebSocketConnection($transport, false, new WebSocketOptions());

        $this->assertNull($connection->receive(0.5));

        $frames = $transport->writtenFrames(false);
        $this->assertCount(1, $frames);
        $this->assertSame(Opcode::Close, $frames[0]->opcode);
        $this->assertSame('', $frames[0]->payload);
    }

    #[Test]
    public function oversizedFrameAndReassembledMessageThrow1009(): void
    {
        $transport = new ScriptedTransport([FrameCodec::encode(Opcode::Binary, \str_repeat('a', 11))]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions(maxFrameBytes: 10, maxMessageBytes: 100));

        $error = $this->assertThrows(MessageTooBigException::class, static fn () => $connection->receive(0.5));
        $this->assertSame(1009, $error->getCloseCode());
        $this->assertSame(1009, self::closeCode($transport->writtenFrames(true)[0]->payload));

        $initial = FrameCodec::encode(Opcode::Text, 'abc', false) . FrameCodec::encode(Opcode::Continuation, 'def', true);
        $transport = new ScriptedTransport([$initial]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions(maxFrameBytes: 100, maxMessageBytes: 5));

        $error = $this->assertThrows(MessageTooBigException::class, static fn () => $connection->receive(0.5));
        $this->assertSame(1009, $error->getCloseCode());
        $this->assertSame(1009, self::closeCode($transport->writtenFrames(true)[0]->payload));
    }

    #[Test]
    public function closeIsIdempotentAndSendingAfterCloseFails(): void
    {
        $transport = new ScriptedTransport([]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $connection->close(1000, 'bye');
        $connection->close();
        $connection->close(1001, 'ignored');

        $this->assertTrue($connection->isClosed());
        $frames = $transport->writtenFrames(true);
        $this->assertCount(1, $frames);
        $this->assertSame(Opcode::Close, $frames[0]->opcode);
        $this->assertSame(1000, self::closeCode($frames[0]->payload));
        $this->assertSame('bye', \substr($frames[0]->payload, 2));

        $this->assertThrows(ConnectionClosedException::class, static fn () => $connection->sendText('x'));
        $this->assertThrows(ConnectionClosedException::class, static fn () => $connection->sendBinary('x'));
        $this->assertThrows(ConnectionClosedException::class, static fn () => $connection->send(Message::text('x')));
        $this->assertThrows(ConnectionClosedException::class, static fn () => $connection->ping('p'));
        $this->assertThrows(ConnectionClosedException::class, static fn () => $connection->pong('p'));
    }

    #[Test]
    public function sendValidatesArgumentsAndEncodesFrames(): void
    {
        $transport = new ScriptedTransport([]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $this->assertThrows(\InvalidArgumentException::class, static fn () => $connection->close(1005));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => $connection->close(1000, \str_repeat('a', 124)));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => $connection->close(1000, "\xFF"));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => $connection->ping(\str_repeat('a', 126)));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => $connection->pong(\str_repeat('a', 126)));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => $connection->sendText("\xFF"));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => $connection->send(Message::text("\xFF")));
        $this->assertFalse($connection->isClosed());
        $this->assertSame([], $transport->written);

        $connection->sendText('hi');
        $connection->sendBinary("\x00\xFF");
        $connection->send(Message::text('msg'));
        $connection->ping('p');
        $connection->ping(\str_repeat('a', 125));
        $connection->pong('q');

        $frames = $transport->writtenFrames(true);
        $this->assertCount(6, $frames);
        $this->assertSame(Opcode::Text, $frames[0]->opcode);
        $this->assertSame('hi', $frames[0]->payload);
        $this->assertSame(Opcode::Binary, $frames[1]->opcode);
        $this->assertSame("\x00\xFF", $frames[1]->payload);
        $this->assertSame(Opcode::Text, $frames[2]->opcode);
        $this->assertSame('msg', $frames[2]->payload);
        $this->assertSame(Opcode::Ping, $frames[3]->opcode);
        $this->assertSame('p', $frames[3]->payload);
        $this->assertSame(\str_repeat('a', 125), $frames[4]->payload);
        $this->assertSame(Opcode::Pong, $frames[5]->opcode);
        $this->assertSame('q', $frames[5]->payload);
    }

    #[Test]
    public function fragmentationSplitsOutgoingMessagesByMaxFrameBytes(): void
    {
        $transport = new ScriptedTransport([]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());
        $payload = \str_repeat('a', 2_097_157);

        $connection->sendText($payload);

        $frames = $transport->writtenFrames(true);
        $this->assertCount(3, $frames);
        $this->assertSame(Opcode::Text, $frames[0]->opcode);
        $this->assertFalse($frames[0]->fin);
        $this->assertSame(1_048_576, \strlen($frames[0]->payload));
        $this->assertSame(Opcode::Continuation, $frames[1]->opcode);
        $this->assertFalse($frames[1]->fin);
        $this->assertSame(1_048_576, \strlen($frames[1]->payload));
        $this->assertSame(Opcode::Continuation, $frames[2]->opcode);
        $this->assertTrue($frames[2]->fin);
        $this->assertSame(5, \strlen($frames[2]->payload));

        $received = new WebSocketConnection(
            new ScriptedTransport([$transport->writtenBytes()]),
            false,
            new WebSocketOptions(),
        );
        $message = $received->receive(0.5);
        $this->assertNotNull($message);
        $this->assertSame($payload, $message->payload);
    }

    #[Test]
    public function sendingRejectsMessagesAboveMaxMessageBytes(): void
    {
        $transport = new ScriptedTransport([]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions(maxFrameBytes: 100, maxMessageBytes: 50));

        $error = $this->assertThrows(MessageTooBigException::class, static fn () => $connection->sendText(\str_repeat('a', 51)));
        $this->assertSame(1009, $error->getCloseCode());
        $this->assertFalse($connection->isClosed());
        $this->assertSame([], $transport->written);

        $this->assertThrows(MessageTooBigException::class, static fn () => $connection->send(Message::binary(\str_repeat('b', 51))));
        $this->assertEmpty($transport->written);
    }

    #[Test]
    public function writeFailureMarksConnectionClosed(): void
    {
        $transport = new ScriptedTransport([]);
        $transport->writeError = new TimeoutException('write timed out after partial write');
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $this->assertThrows(TimeoutException::class, static fn () => $connection->sendText('payload'));
        $this->assertTrue($connection->isClosed());
        $this->assertTrue($transport->closed);
        $this->assertThrows(ConnectionClosedException::class, static fn () => $connection->sendText('again'));
    }

    #[Test]
    public function ioAwaitRejectsExpiredTimeoutInsteadOfWaitingForever(): void
    {
        $stream = \fopen('php://memory', 'r+');
        $this->assertIsResource($stream);

        foreach ([0.0, -0.1] as $timeout) {
            try {
                \Renesans\WebSocket\Internal\Io::await(true, $stream, $timeout, 'expired');
                $this->fail('Expected expired timeout');
            } catch (TimeoutException $error) {
                $this->assertSame('expired', $error->getMessage());
            }
        }

        \fclose($stream);
    }

    private static function closeCode(string $payload): int
    {
        $unpacked = \unpack('ncode', \substr($payload, 0, 2));
        self::assertIsArray($unpacked);

        return $unpacked['code'];
    }

    /**
     * @template T of \Throwable
     * @param class-string<T> $exceptionClass
     * @return T
     */
    private function assertThrows(string $exceptionClass, callable $callback): \Throwable
    {
        try {
            $callback();
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exceptionClass, $error);

            return $error;
        }

        $this->fail('Expected ' . $exceptionClass);
    }
}
