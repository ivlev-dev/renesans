<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\Frame\ConnectionCloseFrame;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\Frame\DatagramFrame;
use Renesans\Quic\Frame\HandshakeDoneFrame;
use Renesans\Quic\Frame\NewTokenFrame;
use Renesans\Quic\Frame\PaddingFrame;
use Renesans\Quic\Frame\PingFrame;
use Renesans\Quic\Frame\ResetStreamAtFrame;
use Renesans\Quic\Frame\ResetStreamFrame;
use Renesans\Quic\Frame\StopSendingFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\Internal\ConnectionAckState;
use Renesans\Quic\Internal\ConnectionFramePolicy;
use Renesans\Quic\Internal\ConnectionPathState;
use Renesans\Quic\Internal\ConnectionPendingApplicationFrames;
use Renesans\Quic\Internal\ConnectionRetryTokens;
use Renesans\Quic\Internal\ConnectionSendScheduler;
use Renesans\Quic\Internal\ConnectionStreamState;
use Renesans\Quic\Internal\ReassemblyBuffer;
use Renesans\Quic\QuicException;
use Renesans\Quic\Transport\TransportParameters;
use Renesans\Quic\VarInt;

final class QuicInternalComponentsTest extends TestCase
{
    private static function pendingStreamLimit(ConnectionStreamState $receiver, int $streamId): ?int
    {
        $pending = $receiver->pendingMaxStreamData();

        return $pending[$streamId] ?? null;
    }

    #[Test]
    public function sendSchedulerOrdersControlUrgencyIncrementalAndFifo(): void
    {
        $scheduler = new ConnectionSendScheduler();
        self::assertSame(['urgency' => 3, 'incremental' => false], $scheduler->priority(0));
        $scheduler->setPriority(4, 7, false);
        $scheduler->setPriority(8, 0, false);
        $scheduler->setPriority(12, 0, true);
        $scheduler->setPriority(16, 0, true);

        $scheduler->enqueue(2, [new StreamFrame(4, 0, 'low')]);
        $scheduler->enqueue(0, [new PingFrame()]);
        $scheduler->enqueue(2, [new StreamFrame(16, 0, 'inc-b')]);
        $scheduler->enqueue(2, [new StreamFrame(8, 0, 'urgent')]);
        $scheduler->enqueue(2, [new StreamFrame(12, 0, 'inc-a')]);
        $scheduler->enqueue(2, [new StreamFrame(12, 1000, 'inc-a2')]);
        $scheduler->enqueue(3, [new StreamFrame(20, 0, 'early')]);
        $scheduler->enqueue(2, [new StreamFrame(16, 1000, 'inc-b2')]);

        self::assertSame(8, $scheduler->count());
        self::assertFalse($scheduler->isEmpty());
        self::assertSame([8, 16, 12, 16, 12, 20, 4], $scheduler->pendingStreamOrder());

        $head = $scheduler->peek();
        self::assertNotNull($head);
        self::assertSame(0, $head['level']);
        self::assertInstanceOf(PingFrame::class, $head['frames'][0]);

        $scheduler->dequeue();
        $head = $scheduler->peek();
        self::assertNotNull($head);
        self::assertInstanceOf(StreamFrame::class, $head['frames'][0]);
        self::assertSame(8, $head['frames'][0]->streamId);

        $scheduler->dropLevel(3);
        self::assertSame(6, $scheduler->count());
        self::assertSame([8, 16, 12, 16, 12, 4], $scheduler->pendingStreamOrder());

        foreach (['negative stream ID' => [-1, 0], 'urgency above max' => [0, 8], 'negative urgency' => [0, -1]] as [$id, $urgency]) {
            try {
                $scheduler->setPriority($id, $urgency);
                self::fail('Expected priority validation failure');
            } catch (QuicException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $scheduler->priority(-1);
            self::fail('Expected negative stream ID rejection');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function ackStateTracksDuplicatesAndBuildsFrames(): void
    {
        $ack = new ConnectionAckState();
        self::assertNull($ack->buildPayload(2));
        self::assertFalse($ack->hasPackets(2));

        self::assertTrue($ack->registerReceived(2, 2, 2));
        self::assertFalse($ack->registerReceived(2, 2, 2));
        self::assertTrue($ack->hasPackets(2));
        self::assertTrue($ack->registerReceived(2, 2, 0));
        self::assertTrue($ack->registerReceived(2, 2, 1));
        self::assertSame(
            "\x02" . VarInt::encode(2) . "\x00\x00" . VarInt::encode(2),
            $ack->buildPayload(2),
        );

        $ack->reset(2);
        $resetPayload = $ack->buildPayload(2);
        self::assertNull($resetPayload);
        $ack->registerReceived(2, 2, 0);
        $ack->registerReceived(2, 2, 2);
        $ack->registerReceived(2, 2, 3);
        $payload = $ack->buildPayload(2);
        self::assertNotNull($payload);
        $frames = FrameCodec::decodeAll($payload);
        self::assertInstanceOf(AckFrame::class, $frames[0]);
        self::assertSame(3, $frames[0]->largestAcknowledged);
        self::assertSame(1, $frames[0]->firstAckRange);
        self::assertSame([['gap' => 0, 'length' => 0]], $frames[0]->ackRanges);
    }

    #[Test]
    public function framePolicyClassifiesEncryptionLevelsAndPacketFrames(): void
    {
        $stream = new StreamFrame(0, 0, 'data');
        self::assertNotNull(ConnectionFramePolicy::violation(
            ConnectionFramePolicy::LEVEL_INITIAL,
            $stream,
            true,
            false,
        ));
        self::assertNull(ConnectionFramePolicy::violation(
            ConnectionFramePolicy::LEVEL_APPLICATION,
            $stream,
            true,
            false,
        ));
        self::assertNotNull(ConnectionFramePolicy::violation(
            ConnectionFramePolicy::LEVEL_EARLY,
            $stream,
            true,
            false,
        ));
        self::assertNull(ConnectionFramePolicy::violation(
            ConnectionFramePolicy::LEVEL_EARLY,
            $stream,
            true,
            true,
        ));
        self::assertNotNull(ConnectionFramePolicy::violation(
            ConnectionFramePolicy::LEVEL_APPLICATION,
            new HandshakeDoneFrame(),
            false,
            false,
        ));
        self::assertNull(ConnectionFramePolicy::violation(
            ConnectionFramePolicy::LEVEL_APPLICATION,
            new HandshakeDoneFrame(),
            true,
            false,
        ));
        self::assertNotNull(ConnectionFramePolicy::violation(
            ConnectionFramePolicy::LEVEL_APPLICATION,
            new NewTokenFrame('token'),
            false,
            false,
        ));
        self::assertNull(ConnectionFramePolicy::violation(
            ConnectionFramePolicy::LEVEL_APPLICATION,
            new NewTokenFrame('token'),
            true,
            false,
        ));
        self::assertNotNull(ConnectionFramePolicy::violation(
            ConnectionFramePolicy::LEVEL_INITIAL,
            new ConnectionCloseFrame(1, 0, 'reason', true),
            true,
            false,
        ));
        self::assertNull(ConnectionFramePolicy::violation(
            ConnectionFramePolicy::LEVEL_INITIAL,
            new ConnectionCloseFrame(1, 0, 'reason', false),
            true,
            false,
        ));

        self::assertTrue(ConnectionFramePolicy::requiresApplicationAuthentication($stream));
        self::assertTrue(ConnectionFramePolicy::requiresApplicationAuthentication(new ResetStreamAtFrame(0, 1, 2, 1)));
        self::assertTrue(ConnectionFramePolicy::requiresApplicationAuthentication(new PingFrame()));
        self::assertFalse(ConnectionFramePolicy::requiresApplicationAuthentication(new AckFrame(1)));
        self::assertFalse(ConnectionFramePolicy::requiresApplicationAuthentication(new PaddingFrame(1)));
        self::assertFalse(ConnectionFramePolicy::requiresApplicationAuthentication(new ConnectionCloseFrame(1)));

        self::assertTrue(ConnectionFramePolicy::framesAreAckEliciting([new PingFrame()]));
        self::assertFalse(ConnectionFramePolicy::framesAreAckEliciting([
            new AckFrame(1),
            new PaddingFrame(1),
            new ConnectionCloseFrame(1),
        ]));

        $frames = [
            new CryptoFrame(0, 'crypto'),
            new StreamFrame(0, 0, 'data'),
            new HandshakeDoneFrame(),
            new ResetStreamFrame(0, 1, 2),
            new ResetStreamAtFrame(0, 1, 2, 1),
            new StopSendingFrame(0, 1),
            new DatagramFrame('payload', true),
        ];
        $retransmittable = ConnectionFramePolicy::retransmittableFrames($frames);
        self::assertCount(6, $retransmittable);
        self::assertInstanceOf(CryptoFrame::class, $retransmittable[0]);
        self::assertInstanceOf(StreamFrame::class, $retransmittable[1]);
        self::assertInstanceOf(HandshakeDoneFrame::class, $retransmittable[2]);
        self::assertInstanceOf(ResetStreamFrame::class, $retransmittable[3]);
        self::assertInstanceOf(ResetStreamAtFrame::class, $retransmittable[4]);
        self::assertInstanceOf(StopSendingFrame::class, $retransmittable[5]);
    }

    #[Test]
    public function reassemblyBufferHandlesOutOfOrderOverlapAndPendingChunks(): void
    {
        $buffer = '';
        $pending = [];

        self::assertSame('', ReassemblyBuffer::append($buffer, $pending, 5, 'world'));
        self::assertSame([5 => 'world'], $pending);
        self::assertSame('helloworld', ReassemblyBuffer::append($buffer, $pending, 0, 'hello'));
        self::assertSame([], $pending);
        self::assertSame('', ReassemblyBuffer::append($buffer, $pending, 3, 'lo'));
        self::assertSame('', ReassemblyBuffer::append($buffer, $pending, 12, '!'));
        self::assertSame('??!', ReassemblyBuffer::append($buffer, $pending, 10, '??'));
        self::assertSame('helloworld??!', $buffer);
        self::assertSame('Z', ReassemblyBuffer::append($buffer, $pending, 11, '?!Z'));
        self::assertSame('helloworld??!Z', $buffer);
    }

    #[Test]
    public function retryTokensBindAddressDestinationAndFreshness(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $original = new ConnectionId('original');
        $local = new ConnectionId('localid1');
        $otherDestination = new ConnectionId('otherdst');

        $tokens = new ConnectionRetryTokens(true, 'fixed-secret', 'peer', 60, $clock);
        self::assertTrue($tokens->requiresValidation());
        self::assertFalse($tokens->hasIssuedToken());
        $token = $tokens->issueToken($original);
        self::assertTrue($tokens->hasIssuedToken());
        self::assertNull($tokens->validateIncomingToken($token, $otherDestination, $local));
        $validated = $tokens->validateIncomingToken($token, $local, $local);
        self::assertNotNull($validated);
        self::assertTrue($validated->equals($original));
        self::assertTrue($tokens->isRetryValidated());
        self::assertFalse($tokens->requiresValidation());

        $otherSecret = new ConnectionRetryTokens(true, 'other-secret', 'peer', 60, $clock);
        $otherSecret->issueToken($original);
        self::assertNull($otherSecret->validateIncomingToken($token, $local, $local));

        $otherPeer = new ConnectionRetryTokens(true, 'fixed-secret', 'other-peer', 60, $clock);
        $otherPeer->issueToken($original);
        self::assertNull($otherPeer->validateIncomingToken($token, $local, $local));

        $expired = new ConnectionRetryTokens(true, 'fixed-secret', 'peer', 60, $clock);
        $expiredToken = $expired->issueToken($original);
        $freshAtBoundary = new ConnectionRetryTokens(true, 'fixed-secret', 'peer', 60, $clock);
        $boundaryToken = $freshAtBoundary->issueToken($original);
        $now = 1060;
        self::assertNotNull($freshAtBoundary->validateIncomingToken($boundaryToken, $local, $local));
        $now = 1061;
        self::assertNull($expired->validateIncomingToken($expiredToken, $local, $local));
    }

    #[Test]
    public function streamStateEnforcesDirectionLimitsFlowControlAndReassembly(): void
    {
        $parameters = new TransportParameters(
            initialMaxData: 100,
            initialMaxStreamDataBidiLocal: 50,
            initialMaxStreamDataBidiRemote: 60,
            initialMaxStreamDataUni: 70,
            initialMaxStreamsBidi: 2,
            initialMaxStreamsUni: 1,
        );

        $client = new ConnectionStreamState(true);
        $client->initializeSendLimits($parameters);
        $client->initializeReceiveLimits($parameters);
        self::assertSame(0, $client->openBidirectional(0));
        self::assertSame(4, $client->openBidirectional(0));
        self::assertSame(2, $client->openUnidirectional(2));
        self::assertSame(0, $client->sendOffset(0));
        $client->setSendOffset(0, 10);
        self::assertSame(10, $client->sendOffset(0));
        $client->assertWritable(2);

        try {
            $client->openBidirectional(0);
            self::fail('Expected bidirectional stream limit error');
        } catch (QuicException $exception) {
            self::assertSame('Peer bidirectional stream limit exceeded', $exception->getMessage());
        }

        try {
            $client->openUnidirectional(2);
            self::fail('Expected unidirectional stream limit error');
        } catch (QuicException $exception) {
            self::assertSame('Peer unidirectional stream limit exceeded', $exception->getMessage());
        }

        try {
            $client->assertWritable(3);
            self::fail('Expected client write direction error');
        } catch (QuicException $exception) {
            self::assertSame('Client cannot send data on a server-initiated unidirectional stream', $exception->getMessage());
        }

        $server = new ConnectionStreamState(false);
        $server->initializeSendLimits($parameters);
        $server->initializeReceiveLimits($parameters);
        self::assertSame(1, $server->openBidirectional(1));
        self::assertSame(3, $server->openUnidirectional(3));
        $server->assertWritable(3);

        try {
            $server->assertWritable(2);
            self::fail('Expected server write direction error');
        } catch (QuicException $exception) {
            self::assertSame('Server cannot send data on a client-initiated unidirectional stream', $exception->getMessage());
        }

        $client->assertSendCapacity(0, 0, 50);

        try {
            $client->assertSendCapacity(0, 11, 50);
            self::fail('Expected stream send flow-control error');
        } catch (QuicException $exception) {
            self::assertSame('Stream send flow control limit exceeded', $exception->getMessage());
        }

        $client->recordStreamBytesSent(70);

        try {
            $client->assertSendCapacity(4, 0, 31);
            self::fail('Expected connection send flow-control error');
        } catch (QuicException $exception) {
            self::assertSame('Connection send flow control limit exceeded', $exception->getMessage());
        }

        $client->assertSendCapacity(4, 0, 30);

        $receivedEvents = [];
        $receiver = new ConnectionStreamState(false);
        $receiver->initializeReceiveLimits($parameters);
        $receiver->onStreamData(static function (int $id, string $data, bool $fin) use (&$receivedEvents): void {
            $receivedEvents[] = [$id, $data, $fin];
        });
        $receiver->handleStreamFrame(new StreamFrame(0, 5, 'world', true));
        $receiver->handleStreamFrame(new StreamFrame(0, 0, 'hello', false));
        self::assertSame([
            [0, 'helloworld', true],
        ], $receivedEvents);
        self::assertSame('helloworld', $receiver->receivedStreamData(0));
        self::assertTrue($receiver->isStreamFinished(0));
        self::assertNull($receiver->pendingMaxData());
        self::assertSame([], $receiver->pendingMaxStreamData());
        self::assertSame('helloworld', $receiver->consumeStreamData(0));
        self::assertSame('', $receiver->receivedStreamData(0));
        self::assertSame(110, $receiver->pendingMaxData());
        self::assertSame(70, self::pendingStreamLimit($receiver, 0));
        $receiver->clearPendingFlowControl();
        self::assertSame([], $receiver->pendingMaxStreamData());
        $receiver->handleStreamFrame(new StreamFrame(4, 0, \str_repeat('y', 50)));
        self::assertSame(50, \strlen($receiver->receivedStreamData(4)));
        self::assertNull($receiver->pendingMaxData());
        self::assertSame([], $receiver->pendingMaxStreamData());
        self::assertSame(\str_repeat('y', 50), $receiver->consumeStreamData(4));
        self::assertSame(160, $receiver->pendingMaxData());
        self::assertSame(110, self::pendingStreamLimit($receiver, 4));
        $receiver->clearPendingFlowControl();
        self::assertSame([], $receiver->pendingMaxStreamData());

        $resetEvents = [];
        $receiver->onStreamReset(static function (int $id, int $errorCode, ?int $reliableSize) use (&$resetEvents): void {
            $resetEvents[] = [$id, $errorCode, $reliableSize];
        });
        $receiver->handleResetStreamAt(4, 7, 3);
        self::assertTrue($receiver->isStreamReset(4));
        self::assertSame(7, $receiver->resetErrorCode(4));
        self::assertSame(3, $receiver->resetReliableSize(4));
        self::assertTrue($receiver->isStreamFinished(4));
        self::assertSame([[4, 7, 3]], $resetEvents);

        $stopEvents = [];
        $receiver->onStopSending(static function (int $id, int $errorCode) use (&$stopEvents): void {
            $stopEvents[] = [$id, $errorCode];
        });
        $receiver->handleStopSending(8, 9);
        self::assertSame(9, $receiver->stopSendingErrorCode(8));
        self::assertSame([[8, 9]], $stopEvents);

        try {
            $receiver->assertWritable(8);
            self::fail('Expected stopped stream write rejection');
        } catch (QuicException $exception) {
            self::assertSame('QUIC stream was stopped by peer', $exception->getMessage());
        }

        $flowReceiver = new ConnectionStreamState(false);
        $flowReceiver->initializeReceiveLimits(new TransportParameters(
            initialMaxData: 30,
            initialMaxStreamDataBidiRemote: 50,
            initialMaxStreamsBidi: 1,
        ));

        try {
            $flowReceiver->handleStreamFrame(new StreamFrame(0, 0, \str_repeat('x', 31)));
            self::fail('Expected connection receive flow-control error');
        } catch (QuicException $exception) {
            self::assertSame('Connection receive flow control limit exceeded', $exception->getMessage());
        }

        try {
            $flowReceiver->handleStreamFrame(new StreamFrame(0, 0, \str_repeat('x', 51)));
            self::fail('Expected stream receive flow-control error');
        } catch (QuicException $exception) {
            self::assertSame('Stream receive flow control limit exceeded', $exception->getMessage());
        }
    }

    #[Test]
    public function streamStateEnforcesPeerInitiatedStreamLimits(): void
    {
        $parameters = new TransportParameters(
            initialMaxData: 1_000_000,
            initialMaxStreamDataBidiLocal: 10_000,
            initialMaxStreamDataBidiRemote: 10_000,
            initialMaxStreamDataUni: 10_000,
            initialMaxStreamsBidi: 1,
            initialMaxStreamsUni: 1,
        );

        $server = new ConnectionStreamState(false);
        $server->initializeReceiveLimits($parameters);
        $server->handleStreamFrame(new StreamFrame(0, 0, 'peer-bidi'));
        $server->handleStreamFrame(new StreamFrame(1, 0, 'local-bidi-answer'));
        $server->handleStreamFrame(new StreamFrame(2, 0, 'peer-uni'));

        try {
            $server->handleStreamFrame(new StreamFrame(4, 0, 'too-many-bidi'));
            self::fail('Expected peer bidirectional stream limit error');
        } catch (QuicException $exception) {
            self::assertSame('Peer bidirectional stream limit exceeded', $exception->getMessage());
        }

        try {
            $server->handleStreamFrame(new StreamFrame(6, 0, 'too-many-uni'));
            self::fail('Expected peer unidirectional stream limit error');
        } catch (QuicException $exception) {
            self::assertSame('Peer unidirectional stream limit exceeded', $exception->getMessage());
        }

        try {
            $server->handleResetStream(4, 1);
            self::fail('Expected peer bidirectional reset stream limit error');
        } catch (QuicException $exception) {
            self::assertSame('Peer bidirectional stream limit exceeded', $exception->getMessage());
        }

        $client = new ConnectionStreamState(true);
        $client->initializeReceiveLimits($parameters);
        $client->handleStreamFrame(new StreamFrame(1, 0, 'server-bidi'));
        $client->handleStreamFrame(new StreamFrame(3, 0, 'server-uni'));

        try {
            $client->handleStreamFrame(new StreamFrame(5, 0, 'too-many-server-bidi'));
            self::fail('Expected peer bidirectional stream limit error for client');
        } catch (QuicException $exception) {
            self::assertSame('Peer bidirectional stream limit exceeded', $exception->getMessage());
        }

        try {
            $client->handleStreamFrame(new StreamFrame(7, 0, 'too-many-server-uni'));
            self::fail('Expected peer unidirectional stream limit error for client');
        } catch (QuicException $exception) {
            self::assertSame('Peer unidirectional stream limit exceeded', $exception->getMessage());
        }
    }

    #[Test]
    public function pathStateManagesConnectionIdsAndValidation(): void
    {
        $path = new ConnectionPathState();
        $primary = new ConnectionId('primary1');
        $path->registerLocalConnectionId(0, $primary);
        self::assertTrue($path->matchesLocalConnectionId('primary1'));
        self::assertFalse($path->matchesLocalConnectionId('unknown1'));

        $issued = $path->issueLocalConnectionId();
        self::assertSame(1, $issued['sequence']);
        self::assertTrue($path->matchesLocalConnectionId($issued['connectionId']->bytes));
        $path->retireLocalConnectionId(1);
        self::assertFalse($path->matchesLocalConnectionId($issued['connectionId']->bytes));
        self::assertTrue($path->matchesLocalConnectionId('primary1'));

        $peer1 = new ConnectionId('peer-one');
        $peer2 = new ConnectionId('peer-two');
        $peer3 = new ConnectionId('peer-three');
        $token1 = \str_repeat("\x01", 16);
        $token2 = \str_repeat("\x02", 16);
        $token3 = \str_repeat("\x03", 16);
        $path->handleNewConnectionId(1, $peer1, $token1, 0);
        $path->handleNewConnectionId(2, $peer2, $token2, 0);
        $first = $path->rotatePeerConnectionId();
        self::assertNotNull($first);
        self::assertSame(0, $first['oldSequence']);
        self::assertTrue($first['connectionId']->equals($peer1));
        $second = $path->rotatePeerConnectionId();
        self::assertNotNull($second);
        self::assertSame(1, $second['oldSequence']);
        self::assertTrue($second['connectionId']->equals($peer2));
        self::assertNull($path->rotatePeerConnectionId());

        $retire = new ConnectionPathState();
        $retire->handleNewConnectionId(1, $peer1, $token1, 0);
        $retire->handleNewConnectionId(2, $peer2, $token2, 0);
        $retire->handleNewConnectionId(3, $peer3, $token3, 2);
        $change = $retire->takeActivePeerChange();
        self::assertNotNull($change);
        self::assertSame(2, $change['sequence']);
        self::assertTrue($change['connectionId']->equals($peer2));
        self::assertSame([1, 0], $retire->takeRetiredPeerSequences());
        $rotated = $retire->rotatePeerConnectionId();
        self::assertNotNull($rotated);
        self::assertSame(2, $rotated['oldSequence']);
        self::assertTrue($rotated['connectionId']->equals($peer3));

        try {
            $path->startPathChallenge('short');
            self::fail('Expected path challenge length error');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('PATH_CHALLENGE data must be 8 bytes', $exception->getMessage());
        }

        self::assertSame('12345678', $path->startPathChallenge('12345678'));
        self::assertFalse($path->isPathValidated());
        $path->handlePathResponse('87654321');
        self::assertFalse($path->isPathValidated());
        $path->handlePathResponse('12345678');
        self::assertTrue($path->isPathValidated());
        $path->startPathChallenge(null);
        self::assertFalse($path->isPathValidated());
    }

    #[Test]
    public function pendingApplicationFrameBufferIsBoundedAndDrains(): void
    {
        $buffer = new ConnectionPendingApplicationFrames();
        self::assertTrue($buffer->isEmpty());

        for ($index = 0; $index < 256; $index++) {
            self::assertTrue($buffer->buffer(new PingFrame()));
        }

        self::assertFalse($buffer->isEmpty());
        self::assertFalse($buffer->buffer(new PingFrame()));
        $frames = $buffer->drain();
        self::assertCount(256, $frames);
        self::assertTrue($buffer->isEmpty());

        $oversized = $buffer->buffer(new StreamFrame(0, 0, \str_repeat('x', 1_048_577)));
        self::assertFalse($oversized);
        self::assertTrue($buffer->isEmpty());
    }
}
