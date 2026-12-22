<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportStream;
use Renesans\Quic\WebTransport\Http2\InMemoryStreamTransport;
use Renesans\Quic\WebTransport\Http2\Internal\BlockedEventQueue;
use Renesans\Quic\WebTransport\Http2\Internal\CapsuleDispatcher;
use Renesans\Quic\WebTransport\Http2\Internal\CapsuleReceiveBuffer;
use Renesans\Quic\WebTransport\Http2\Internal\ConnectHeaders;
use Renesans\Quic\WebTransport\Http2\Internal\DatagramQueue;
use Renesans\Quic\WebTransport\Http2\Internal\SessionCloseCodec;
use Renesans\Quic\WebTransport\Http2\Internal\SessionFlowControl;
use Renesans\Quic\WebTransport\Http2\Internal\SessionLifecycle;
use Renesans\Quic\WebTransport\Http2\Internal\StreamRegistry;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2ProtocolException;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;
use Renesans\Quic\WebTransport\WebTransportCapsule;

final class WebTransportHttp2InternalComponentsTest extends TestCase
{
    #[Test]
    public function connectHeadersBuildAndValidateExtendedConnect(): void
    {
        $pairs = ConnectHeaders::connect('example.test', '/wt', ['x-test' => '1']);

        self::assertSame([
            [':method', 'CONNECT'],
            [':protocol', 'webtransport'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/wt'],
            ['x-test', '1'],
        ], $pairs);
        self::assertTrue(ConnectHeaders::isWebTransportConnect($pairs));
        self::assertSame(
            [['x-a', '1'], ['x-b', '2'], ['x-b', '3']],
            ConnectHeaders::normalize(['x-a' => '1', 'x-b' => ['2', '3']]),
        );
        self::assertSame([[':status', '200']], ConnectHeaders::normalize([[':status', '200']]));
        self::assertSame(200, ConnectHeaders::responseStatus([[':status', '200']]));
        self::assertSame(200, ConnectHeaders::responseStatus([[':STATUS', '200']]));
        self::assertSame(0, ConnectHeaders::responseStatus([['x-test', '1']]));
        self::assertNull(ConnectHeaders::responseStatus([[':status', 'abc']]));

        try {
            ConnectHeaders::validate([
                [':method', 'CONNECT'],
                [':protocol', 'webtransport'],
                [':scheme', 'http'],
                [':authority', 'example.test'],
                [':path', '/wt'],
            ]);
            self::fail('http scheme must be rejected');
        } catch (Http3Exception $exception) {
            self::assertSame('WebTransport extended CONNECT requires :scheme=https', $exception->getMessage());
        }

        try {
            ConnectHeaders::normalize([['only-one']]);
            self::fail('Malformed header pair must be rejected');
        } catch (Http3Exception $exception) {
            self::assertSame('Invalid HTTP/2 header pair', $exception->getMessage());
        }
    }

    #[Test]
    public function lifecycleTracksStatesAndDeliversCallbacks(): void
    {
        $session = new Http2WebTransportSession(new InMemoryStreamTransport(), 1, true);
        $lifecycle = new SessionLifecycle();
        $events = [];

        $lifecycle->onEstablished($session, static function (Http2WebTransportSession $s) use (&$events): void {
            $events[] = 'established:' . $s->sessionId;
        });
        $lifecycle->onDraining($session, static function () use (&$events): void {
            $events[] = 'draining';
        });
        $lifecycle->onClosed($session, static function () use (&$events): void {
            $events[] = 'closed';
        });

        self::assertFalse($lifecycle->isEstablished());
        self::assertTrue($lifecycle->markEstablished($session));
        self::assertFalse($lifecycle->markEstablished($session));
        $lifecycle->onEstablished($session, static function () use (&$events): void {
            $events[] = 'immediate-established';
        });
        self::assertSame(['established:1', 'immediate-established'], $events);

        self::assertTrue($lifecycle->markRejected());
        self::assertTrue($lifecycle->isRejected());

        $lifecycle->markDraining($session, 7, 'grace');
        $lifecycle->markDraining($session, 8, 'grace-2');
        self::assertTrue($lifecycle->isDraining());
        self::assertSame(8, $lifecycle->drainErrorCode());
        self::assertSame('grace-2', $lifecycle->drainReason());
        self::assertSame(['established:1', 'immediate-established', 'draining'], $events);

        $lifecycle->onDraining($session, static function () use (&$events): void {
            $events[] = 'immediate-draining';
        });
        self::assertSame('immediate-draining', $events[3]);

        $lifecycle->recordProtocolError(WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR);
        self::assertSame(WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR, $lifecycle->protocolErrorCode());
        self::assertTrue($lifecycle->finishClose(9, 'bye', true));
        self::assertFalse($lifecycle->finishClose(10, 'late', false));
        self::assertTrue($lifecycle->isClosed());
        self::assertTrue($lifecycle->isClosedByPeer());
        self::assertSame(9, $lifecycle->closeErrorCode());
        self::assertSame('bye', $lifecycle->closeReason());

        $lifecycle->onClosed($session, static function () use (&$events): void {
            $events[] = 'immediate-closed';
        });
        self::assertContains('immediate-closed', $events);
        $callbacks = $lifecycle->takeClosedCallbacks();
        self::assertCount(1, $callbacks);
        self::assertSame([], $lifecycle->takeClosedCallbacks());
    }

    #[Test]
    public function flowControlValidatesLimitsAccountsDataAndDeduplicatesBlocked(): void
    {
        try {
            new SessionFlowControl(initialMaxData: -1);
            self::fail('Negative flow-control limit must be rejected');
        } catch (Http3Exception $exception) {
            self::assertSame('WebTransport flow control limits must not be negative', $exception->getMessage());
        }

        try {
            new SessionFlowControl(initialMaxStreamsBidi: WebTransportHttp2Settings::MAX_STREAM_COUNT + 1);
            self::fail('Stream limit above 2^60 must be rejected');
        } catch (Http3Exception $exception) {
            self::assertSame('WebTransport stream limit exceeds 2^60', $exception->getMessage());
        }

        $flow = new SessionFlowControl(
            initialMaxData: 10,
            initialMaxStreamsBidi: 1,
            initialMaxStreamsUni: 1,
            initialRecvMaxData: 8,
            initialRecvMaxStreamsBidi: 2,
            initialRecvMaxStreamsUni: 2,
            initialSendStreamDataUni: 20,
            initialSendStreamDataLocalBidi: 30,
            initialSendStreamDataRemoteBidi: 40,
            initialRecvStreamDataUni: 50,
            initialRecvStreamDataLocalBidi: 60,
            initialRecvStreamDataRemoteBidi: 70,
        );

        self::assertSame(10, $flow->sendMaxData());
        self::assertSame(8, $flow->receiveMaxData());
        self::assertSame(1, $flow->sendMaxStreams(true));
        self::assertSame(2, $flow->receiveMaxStreams(false));
        self::assertSame(20, $flow->sendMaxStreamData(true, false));
        self::assertSame(40, $flow->sendMaxStreamData(false, false));
        self::assertSame(30, $flow->sendMaxStreamData(false, true));
        self::assertSame(50, $flow->receiveMaxStreamDataUni());
        self::assertSame(60, $flow->receiveMaxStreamDataLocalBidi());
        self::assertSame(70, $flow->receiveMaxStreamDataRemoteBidi());

        self::assertFalse($flow->wouldExceedSendData(10));
        $flow->recordSentData(10);
        self::assertTrue($flow->wouldExceedSendData(1));
        self::assertFalse($flow->wouldExceedReceiveData(8));
        $flow->recordReceivedData(5);
        self::assertTrue($flow->wouldExceedReceiveData(4));

        self::assertTrue($flow->canOpenStream(true));
        self::assertSame(1, $flow->allocateLocalStreamId(true, true));
        self::assertFalse($flow->canOpenStream(true));
        self::assertSame(3, $flow->allocateLocalStreamId(false, true));
        self::assertFalse($flow->canOpenStream(false));

        $client = new SessionFlowControl();
        self::assertSame(0, $client->allocateLocalStreamId(true, false));
        self::assertSame(4, $client->allocateLocalStreamId(true, false));
        self::assertSame(2, $client->allocateLocalStreamId(false, false));
        self::assertSame(6, $client->allocateLocalStreamId(false, false));

        $flow->advanceRemoteHighWater(false, 2);
        self::assertSame(2, $flow->remoteHighWater(false));
        self::assertSame(0, $flow->remoteHighWater(true));

        self::assertSame(10, $flow->reserveDataBlocked(null));
        self::assertNull($flow->reserveDataBlocked(null));
        $flow->updateSendMaxData(20);
        self::assertSame(20, $flow->reserveDataBlocked(null));
        self::assertSame(1, $flow->reserveStreamsBlocked(false, null));
        self::assertNull($flow->reserveStreamsBlocked(false, null));
        self::assertTrue($flow->reserveStreamDataBlocked(4, 7));
        self::assertFalse($flow->reserveStreamDataBlocked(4, 7));
        self::assertTrue($flow->reserveStreamDataBlocked(4, 8));
        $flow->clearStreamDataBlocked(4);
        self::assertTrue($flow->reserveStreamDataBlocked(4, 8));

        try {
            $flow->reserveStreamsBlocked(true, WebTransportHttp2Settings::MAX_STREAM_COUNT + 1);
            self::fail('Out-of-range blocked streams limit must be rejected');
        } catch (Http3Exception $exception) {
            self::assertSame('WebTransport maximum streams must be in range 0..2^60', $exception->getMessage());
        }

        $flow->recordBlockedDataLimit(11);
        $flow->recordBlockedStreamsLimit(true, 12);
        $flow->recordBlockedStreamsLimit(false, 13);
        self::assertSame(11, $flow->blockedDataLimit());
        self::assertSame(12, $flow->blockedStreamsLimit(true));
        self::assertSame(13, $flow->blockedStreamsLimit(false));

        $flow->grantMaxData(30);
        self::assertSame(30, $flow->receiveMaxData());
        $flow->grantMaxStreams(true, 5);
        self::assertSame(5, $flow->receiveMaxStreams(true));

        try {
            $flow->grantMaxData(30);
            self::fail('Non-increasing MAX_DATA grant must be rejected');
        } catch (Http3Exception $exception) {
            self::assertSame('WebTransport maximum data must strictly increase', $exception->getMessage());
        }

        $flow->applyReceiveLimits(100, 3, 4, 5, 6, 7);
        self::assertSame(100, $flow->receiveMaxData());
        self::assertSame(3, $flow->receiveMaxStreams(true));
        self::assertSame(4, $flow->receiveMaxStreams(false));
        self::assertSame(5, $flow->receiveMaxStreamDataUni());
        self::assertSame(6, $flow->receiveMaxStreamDataLocalBidi());
        self::assertSame(7, $flow->receiveMaxStreamDataRemoteBidi());

        try {
            $flow->applyReceiveLimits(-1, 0, 0, 0, 0, 0);
            self::fail('Negative receive limit must be rejected');
        } catch (Http3Exception $exception) {
            self::assertSame('WebTransport flow control limits must not be negative', $exception->getMessage());
        }

        $flow->applyPeerHeaderLimits(['u' => 25, 'bl' => 45, 'br' => 35]);
        self::assertSame(25, $flow->sendMaxStreamDataUni());
        self::assertSame(45, $flow->sendMaxStreamDataRemoteBidi());
        self::assertSame(35, $flow->sendMaxStreamDataLocalBidi());
        $flow->updateSendMaxStreams(true, 9);
        self::assertSame(9, $flow->sendMaxStreams(true));
        $flow->clearAllStreamDataBlocked();
    }

    #[Test]
    public function streamRegistryTracksCreatesRemovesAndBuffersIncoming(): void
    {
        $session = new Http2WebTransportSession(new InMemoryStreamTransport(), 1, true);
        $registry = new StreamRegistry();

        $remoteBidi = $registry->create($session, 0, 1, true, false, 111, 222);
        self::assertTrue($remoteBidi->canRead());
        self::assertTrue($remoteBidi->canWrite());
        self::assertFalse($remoteBidi->localInitiated);
        self::assertTrue($remoteBidi->bidirectional);
        self::assertSame(111, $remoteBidi->sendMaxStreamData());
        self::assertSame(222, $remoteBidi->receiveMaxStreamData());
        self::assertSame($remoteBidi, $registry->get(0));
        self::assertSame($remoteBidi, $registry->require(0));

        $remoteUni = $registry->create($session, 2, 1, true, true, 0, 333);
        self::assertTrue($remoteUni->canRead());
        self::assertFalse($remoteUni->canWrite());
        self::assertFalse($remoteUni->bidirectional);
        self::assertSame(0, $remoteUni->sendMaxStreamData());
        self::assertSame(333, $remoteUni->receiveMaxStreamData());

        $localUni = $registry->create($session, 3, 1, false, true, 444, 0);
        self::assertFalse($localUni->canRead());
        self::assertTrue($localUni->canWrite());
        self::assertTrue($localUni->localInitiated);
        self::assertFalse($localUni->bidirectional);

        self::assertSame(3, $registry->count());
        self::assertTrue($registry->removeIfSame($remoteUni));
        self::assertFalse($registry->removeIfSame($remoteUni));
        self::assertNull($registry->get(2));

        try {
            $registry->require(99);
            self::fail('Unknown stream must be rejected');
        } catch (WebTransportHttp2ProtocolException $exception) {
            self::assertSame(WebTransportHttp2Settings::WT_STREAM_STATE_ERROR, $exception->http2ErrorCode);
            self::assertSame('Unknown WebTransport stream: 99', $exception->getMessage());
        }

        $delivered = [];
        $callback = static function (Http2WebTransportStream $stream) use (&$delivered): void {
            $delivered[] = $stream->streamId;
        };
        for ($i = 0; $i < StreamRegistry::MAX_PENDING_INCOMING_STREAMS; $i++) {
            $registry->registerIncoming($registry->create($session, 100 + $i, 1, true, false, 0, 1));
        }
        self::assertCount(StreamRegistry::MAX_PENDING_INCOMING_STREAMS, $registry->pendingIncoming());
        self::assertCount(\count($registry->all()), $registry->allWithPending());

        $registry->onStream($callback);
        self::assertSame([], $registry->pendingIncoming());
        self::assertCount(StreamRegistry::MAX_PENDING_INCOMING_STREAMS, $delivered);

        $bounded = new StreamRegistry();
        for ($i = 0; $i < StreamRegistry::MAX_PENDING_INCOMING_STREAMS; $i++) {
            $bounded->registerIncoming($bounded->create($session, $i * 4, 1, true, false, 0, 1));
        }
        try {
            $bounded->registerIncoming($bounded->create($session, StreamRegistry::MAX_PENDING_INCOMING_STREAMS * 4, 1, true, false, 0, 1));
            self::fail('Pending incoming stream limit must be enforced');
        } catch (WebTransportHttp2ProtocolException $exception) {
            self::assertSame(WebTransportHttp2Settings::WT_ERROR, $exception->http2ErrorCode);
            self::assertSame('WebTransport pending incoming stream limit reached', $exception->getMessage());
        }

        $registry->clear();
        self::assertSame([], $registry->all());
        self::assertSame([], $registry->pendingIncoming());
    }

    #[Test]
    public function datagramQueueBoundsPendingDatagramsAndFlushesToCallbacks(): void
    {
        $queue = new DatagramQueue();
        $queue->deliver('before-establish', false);
        self::assertSame(1, $queue->pendingCount());
        self::assertSame(16, $queue->pendingBytes());

        $first = [];
        $second = [];
        $queue->onDatagram(static function (string $payload) use (&$first): void {
            $first[] = $payload;
        });
        self::assertSame(['before-establish'], $first);

        $queue->onDatagram(static function (string $payload) use (&$second): void {
            $second[] = $payload;
        });
        $queue->deliver('after-establish', true);
        self::assertSame(['before-establish', 'after-establish'], $first);
        self::assertSame(['after-establish'], $second);

        $queue->deliver('queued-no-callbacks', false);
        $queue->flushPending();
        self::assertSame(['before-establish', 'after-establish', 'queued-no-callbacks'], $first);

        $queue->clear();
        self::assertSame(0, $queue->pendingCount());
        self::assertSame(0, $queue->pendingBytes());

        $bounded = new DatagramQueue();
        for ($i = 0; $i < DatagramQueue::MAX_PENDING_DATAGRAMS + 10; $i++) {
            $bounded->deliver('x', false);
        }
        self::assertSame(DatagramQueue::MAX_PENDING_DATAGRAMS, $bounded->pendingCount());

        $byteBounded = new DatagramQueue();
        $byteBounded->deliver(\str_repeat('a', 600_000), false);
        $byteBounded->deliver(\str_repeat('a', 600_000), false);
        self::assertSame(1, $byteBounded->pendingCount());
        self::assertSame(600_000, $byteBounded->pendingBytes());
    }

    #[Test]
    public function blockedEventQueueDropsOldestPendingEvents(): void
    {
        $events = new BlockedEventQueue();
        for ($i = 0; $i < BlockedEventQueue::MAX_PENDING_EVENTS + 3; $i++) {
            $events->emit('data', $i);
        }
        self::assertSame(BlockedEventQueue::MAX_PENDING_EVENTS, $events->pendingCount());

        $received = [];
        $events->onBlocked(static function (string $kind, int $limit) use (&$received): void {
            $received[] = [$kind, $limit];
        });
        self::assertCount(BlockedEventQueue::MAX_PENDING_EVENTS, $received);
        self::assertSame(['data', 3], $received[0]);

        $events->onBlocked(static function (string $kind, int $limit) use (&$received): void {
            $received[] = ['second:' . $kind, $limit];
        });
        $events->emit('streams_bidi', 7);
        $count = \count($received);
        self::assertSame(['streams_bidi', 7], $received[$count - 2]);
        self::assertSame(['second:streams_bidi', 7], $received[$count - 1]);

        $events->clear();
        self::assertSame(0, $events->pendingCount());
    }

    #[Test]
    public function capsuleReceiveBufferWithholdsPartialCapsuleCredit(): void
    {
        $buffer = new CapsuleReceiveBuffer();
        $seen = [];
        $released = [];
        $process = static function (Capsule $capsule, int $uncredited) use (&$seen): bool {
            $seen[] = [$capsule->type, $capsule->value, $uncredited];

            return true;
        };
        $open = static fn (): bool => false;
        $release = static function (int $bytes) use (&$released): void {
            $released[] = $bytes;
        };

        $full = CapsuleCodec::encode(new Capsule(WebTransportCapsule::STREAM, VarInt::encode(0) . 'hello'));
        $cut = 3;
        $first = \substr($full, 0, $cut);
        $second = \substr($full, $cut);

        self::assertSame(0, $buffer->receive($first, $process, $open, $release));
        self::assertSame($cut, $buffer->bufferedBytes());
        self::assertSame($cut, $buffer->uncreditedBytes());
        self::assertSame([], [...$seen]);

        self::assertSame(\strlen($second), $buffer->receive($second, $process, $open, $release));
        self::assertCount(1, $seen);
        self::assertSame([WebTransportCapsule::STREAM, VarInt::encode(0) . 'hello', \strlen($full)], $seen[0]);
        self::assertSame([$cut], $released);
        self::assertSame(0, $buffer->bufferedBytes());
        self::assertSame(0, $buffer->uncreditedBytes());

        $large = CapsuleCodec::encode(new Capsule(WebTransportCapsule::PADDING, \str_repeat('x', 10_000)));
        $chunk = \substr($large, 0, 6000);
        $consumed = $buffer->receive($chunk, $process, $open, $release);
        self::assertSame(6000 - CapsuleReceiveBuffer::MAX_UNCREDITED_BYTES, $consumed);
        self::assertSame(4096, $buffer->uncreditedBytes());
        self::assertSame(6000, $buffer->bufferedBytes());
        $buffer->reset();
        self::assertSame(0, $buffer->bufferedBytes());
        self::assertSame(0, $buffer->uncreditedBytes());

        $asyncBuffer = new CapsuleReceiveBuffer();
        $consumedAsync = $asyncBuffer->receive(
            $full,
            static fn (Capsule $capsule, int $uncredited): bool => false,
            $open,
            $release,
        );
        self::assertSame(0, $consumedAsync);

        $closingBuffer = new CapsuleReceiveBuffer();
        $closed = false;
        $firstCapsule = CapsuleCodec::encode(new Capsule(WebTransportCapsule::PADDING, ''));
        $secondCapsule = CapsuleCodec::encode(new Capsule(WebTransportCapsule::PADDING, ''));
        $consumedClosed = $closingBuffer->receive(
            $firstCapsule . $secondCapsule,
            static function () use (&$closed): bool {
                $closed = true;

                return true;
            },
            static function () use (&$closed): bool {
                return $closed;
            },
            $release,
        );
        self::assertSame(\strlen($secondCapsule), $consumedClosed);
        self::assertSame(0, $closingBuffer->uncreditedBytes());

        try {
            $buffer->receive(
                "\x00" . VarInt::encode(CapsuleCodec::MAX_CAPSULE_SIZE + 1),
                $process,
                $open,
                $release,
            );
            self::fail('Oversized capsule header must be rejected by the decoder');
        } catch (Http3Exception $exception) {
            self::assertStringContainsString('Capsule length exceeds maximum allowed size', $exception->getMessage());
        }
        self::assertSame(0, $buffer->bufferedBytes());
    }

    #[Test]
    public function sessionCloseCodecValidatesPayloadsAndReasons(): void
    {
        $codec = new SessionCloseCodec();
        $codec->assertApplicationErrorCode(0);
        $codec->assertApplicationErrorCode(WebTransportHttp2Settings::MAX_ERROR_CODE);

        $payload = $codec->encodePayload(42, 'привет');
        self::assertSame([42, 'привет'], $codec->parse($payload));
        self::assertSame('', $codec->truncateReason("bad\xFF"));
        self::assertSame('abc', $codec->truncateReason('abc'));

        $long = $codec->truncateReason(\str_repeat('ё', 600));
        self::assertLessThanOrEqual(SessionCloseCodec::MAX_REASON_BYTES, \strlen($long));
        self::assertSame(1, \preg_match('//u', $long));

        try {
            $codec->assertApplicationErrorCode(-1);
            self::fail('Negative error code must be rejected');
        } catch (Http3Exception $exception) {
            self::assertSame('WebTransport error code must be an unsigned 32-bit integer', $exception->getMessage());
        }

        foreach ([
            ["\x00\x01", 'Malformed WT_CLOSE_SESSION payload'],
            [\pack('N', 1) . \str_repeat('a', 1025), 'WT_CLOSE_SESSION reason exceeds 1024 bytes'],
            [\pack('N', 1) . "bad\xFF", 'WT_CLOSE_SESSION reason is not valid UTF-8'],
        ] as [$value, $message]) {
            try {
                $codec->parse($value);
                self::fail('Malformed close payload must be rejected: ' . $message);
            } catch (WebTransportHttp2ProtocolException $exception) {
                self::assertSame(WebTransportHttp2Settings::WT_ERROR, $exception->http2ErrorCode);
                self::assertSame($message, $exception->getMessage());
            }
        }
    }

    #[Test]
    public function capsuleDispatcherUpdatesFlowStreamsAndSessionState(): void
    {
        $session = new Http2WebTransportSession(new InMemoryStreamTransport(), 1, true);
        $session->markEstablished();
        $datagrams = [];
        $session->onDatagram(static function (string $payload) use (&$datagrams): void {
            $datagrams[] = $payload;
        });

        $flow = new SessionFlowControl(
            initialMaxData: 100,
            initialMaxStreamsBidi: 1,
            initialMaxStreamsUni: 1,
            initialRecvMaxData: 100,
            initialRecvMaxStreamsBidi: 4,
            initialRecvMaxStreamsUni: 4,
            initialSendStreamDataRemoteBidi: 100,
            initialRecvStreamDataRemoteBidi: 100,
        );
        $streams = new StreamRegistry();
        $blocked = [];
        $blockedEvents = new BlockedEventQueue();
        $blockedEvents->onBlocked(static function (string $kind, int $limit) use (&$blocked): void {
            $blocked[] = [$kind, $limit];
        });
        $dispatcher = new CapsuleDispatcher(
            $session,
            $flow,
            $streams,
            $blockedEvents,
            new SessionCloseCodec(),
        );

        self::assertTrue($dispatcher->processCapsule(new Capsule(WebTransportCapsule::PADDING, 'junk'), 10));
        self::assertTrue($dispatcher->processCapsule(new Capsule(0x7FFF, 'ignored'), 15));
        self::assertTrue($dispatcher->processCapsule(new Capsule(WebTransportCapsule::DATAGRAM, 'datagram'), 12));
        self::assertSame(['datagram'], $datagrams);

        self::assertTrue($dispatcher->processCapsule(
            new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(150)),
            10,
        ));
        self::assertSame(150, $flow->sendMaxData());

        try {
            $dispatcher->processCapsule(new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(150)), 10);
            self::fail('Non-increasing MAX_DATA must be a protocol error');
        } catch (WebTransportHttp2ProtocolException $exception) {
            self::assertSame(WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR, $exception->http2ErrorCode);
            self::assertSame('WT_MAX_DATA must strictly increase', $exception->getMessage());
        }

        $dispatcher->processCapsule(new Capsule(WebTransportCapsule::DATA_BLOCKED, VarInt::encode(42)), 10);
        $dispatcher->processCapsule(new Capsule(WebTransportCapsule::STREAMS_BLOCKED_UNI, VarInt::encode(3)), 10);
        self::assertSame(42, $flow->blockedDataLimit());
        self::assertSame(3, $flow->blockedStreamsLimit(false));
        self::assertSame([['data', 42], ['streams_uni', 3]], $blocked);

        $received = '';
        $finished = false;
        $streams->onStream(static function (Http2WebTransportStream $stream) use (&$received, &$finished): void {
            $stream->onData(static function (string $data, bool $fin) use (&$received, &$finished): void {
                $received .= $data;
                $finished = $finished || $fin;
            });
        });

        $streamValue = VarInt::encode(0) . 'abc';
        self::assertTrue($dispatcher->processCapsule(
            new Capsule(WebTransportCapsule::STREAM_FIN, $streamValue),
            \strlen($streamValue) + 3,
        ));
        self::assertSame('abc', $received);
        self::assertTrue($finished);
        $stream = $streams->get(0);
        self::assertNotNull($stream);
        self::assertFalse($stream->localInitiated);
        self::assertTrue($stream->bidirectional);
        self::assertTrue($stream->isRemoteFinished());

        try {
            $dispatcher->processCapsule(
                new Capsule(WebTransportCapsule::STREAM, VarInt::encode(4) . \str_repeat('z', 98)),
                110,
            );
            self::fail('Session receive data limit must be enforced');
        } catch (WebTransportHttp2ProtocolException $exception) {
            self::assertSame(WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR, $exception->http2ErrorCode);
            self::assertSame('WebTransport session data limit exceeded', $exception->getMessage());
        }

        $maxStreamData = VarInt::encode(0) . VarInt::encode(200);
        self::assertTrue($dispatcher->processCapsule(
            new Capsule(WebTransportCapsule::MAX_STREAM_DATA, $maxStreamData),
            10,
        ));
        self::assertSame(200, $stream->sendMaxStreamData());

        $badReset = VarInt::encode(0)
            . VarInt::encode(WebTransportHttp2Settings::MAX_ERROR_CODE + 1)
            . VarInt::encode(0);

        try {
            $dispatcher->processCapsule(new Capsule(WebTransportCapsule::RESET_STREAM, $badReset), 20);
            self::fail('RESET_STREAM error code above 32 bits must be rejected');
        } catch (WebTransportHttp2ProtocolException $exception) {
            self::assertSame(WebTransportHttp2Settings::WT_ERROR, $exception->http2ErrorCode);
            self::assertSame('WT_RESET_STREAM error code exceeds 32 bits', $exception->getMessage());
        }

        try {
            $dispatcher->processCapsule(new Capsule(WebTransportCapsule::DRAIN_SESSION, 'bad'), 5);
            self::fail('Non-empty DRAIN_SESSION must be rejected');
        } catch (WebTransportHttp2ProtocolException $exception) {
            self::assertSame(WebTransportHttp2Settings::WT_ERROR, $exception->http2ErrorCode);
            self::assertSame('WT_DRAIN_SESSION payload must be empty', $exception->getMessage());
        }

        self::assertTrue($dispatcher->processCapsule(new Capsule(WebTransportCapsule::DRAIN_SESSION, ''), 2));
        self::assertTrue($session->isDraining());

        self::assertTrue($dispatcher->processCapsule(
            new Capsule(WebTransportCapsule::CLOSE_SESSION, \pack('N', 7) . 'bye'),
            7,
        ));
        self::assertTrue($session->isClosed());
        self::assertTrue($session->isClosedByPeer());
        self::assertSame(7, $session->closeErrorCode());
        self::assertSame('bye', $session->closeReason());
    }
}
