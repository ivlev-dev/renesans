<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests\Connection;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Connection\ConnectionCore;
use Renesans\Http2\Connection\ConnectionError;
use Renesans\Http2\Connection\FlowControl;
use Renesans\Http2\Connection\FlowControlConfig;
use Renesans\Http2\Connection\Role;
use Renesans\Http2\Connection\Stream;
use Renesans\Http2\Connection\StreamRegistry;
use Renesans\Http2\Connection\StreamState;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Frame;
use Renesans\Http2\Settings;

final class StreamFlowControlTest extends TestCase
{
    #[Test]
    public function rolePolicyEncodesStreamParityAndWebTransportCapabilities(): void
    {
        self::assertTrue(Role::Server->isServer());
        self::assertTrue(Role::Client->isClient());
        self::assertTrue(Role::WebTransportServer->isServer());
        self::assertTrue(Role::WebTransportClient->isClient());
        self::assertTrue(Role::Server->expectsPeerPreface());
        self::assertFalse(Role::Client->expectsPeerPreface());
        self::assertTrue(Role::Server->allowsPush());
        self::assertFalse(Role::WebTransportServer->allowsPush());
        self::assertTrue(Role::WebTransportClient->allowsExtendedConnect());
        self::assertFalse(Role::Client->allowsExtendedConnect());

        self::assertTrue(Role::Server->isLocallyInitiated(2));
        self::assertTrue(Role::Server->isPeerInitiated(1));
        self::assertFalse(Role::Server->isLocallyInitiated(3));
        self::assertTrue(Role::Client->isLocallyInitiated(1));
        self::assertTrue(Role::Client->isPeerInitiated(2));
        self::assertFalse(Role::Client->isPeerInitiated(3));
    }

    #[Test]
    public function streamStateTransitionsUpdateLocalAndRemoteHalfClosedStates(): void
    {
        $stream = new Stream(1, true, 65535, 65535);
        self::assertSame(StreamState::Open, $stream->state());
        self::assertTrue($stream->canSend());
        self::assertTrue($stream->canReceive());

        $stream->markHeadersSent();
        $stream->markHeadersReceived();
        self::assertTrue($stream->headersSent);
        self::assertTrue($stream->headersReceived);

        $stream->markLocalEnd();
        self::assertSame(StreamState::HalfClosedLocal, $stream->state());
        self::assertFalse($stream->canSend());
        self::assertTrue($stream->canReceive());

        $stream->markRemoteEnd();
        self::assertSame(StreamState::Closed, $stream->state());
        self::assertTrue($stream->isClosed());

        $remoteClosed = new Stream(3, true, 65535, 65535);
        $remoteClosed->markRemoteEnd();
        self::assertSame(StreamState::HalfClosedRemote, $remoteClosed->state());
        self::assertTrue($remoteClosed->canSend());
        self::assertFalse($remoteClosed->canReceive());
        $remoteClosed->markLocalEnd();
        self::assertSame(StreamState::Closed, $remoteClosed->state());

        $reset = new Stream(5, false, 65535, 65535);
        $reset->pendingReceiveCredit = 42;
        $reset->markReset();
        self::assertSame(StreamState::Closed, $reset->state());
        self::assertTrue($reset->reset);
        self::assertTrue($reset->endStreamSent);
        self::assertTrue($reset->endStreamReceived);
        self::assertSame(0, $reset->pendingReceiveCredit());
    }

    #[Test]
    public function registryTracksRoleAwareIdsIdleStateAndConcurrencyCounts(): void
    {
        $server = new StreamRegistry(Role::Server);
        self::assertSame(2, $server->allocateLocalStreamId());
        self::assertSame(4, $server->allocateLocalStreamId());
        $server->markPeerStreamId(1);
        self::assertTrue($server->isValidNewPeerStreamId(3));
        self::assertFalse($server->isValidNewPeerStreamId(1));
        self::assertFalse($server->isValidNewPeerStreamId(2));
        self::assertFalse($server->isValidNewPeerStreamId(4));
        self::assertTrue($server->isIdleStream(5));
        self::assertTrue($server->isIdleStream(3));
        $server->markPeerStreamId(3);
        self::assertTrue($server->isPreviouslyOpened(3));
        self::assertFalse($server->isPreviouslyOpened(5));

        $peer = new Stream(1, false, 65535, 65535);
        $local = new Stream(4, true, 65535, 65535);
        $server->add($peer);
        $server->add($local);
        self::assertSame(2, $server->count());
        self::assertCount(2, $server);
        self::assertSame(1, $server->activePeerCount());
        self::assertSame(1, $server->activeLocalCount());
        self::assertSame(3, $server->getLastClientStreamId());
        self::assertSame(4, $server->getLastServerStreamId());

        $server->remove($peer);
        self::assertNull($server->get(1));
        self::assertTrue($server->has(4));
        $server->clear();
        self::assertTrue($server->isEmpty());

        $client = new StreamRegistry(Role::Client);
        self::assertSame(1, $client->allocateLocalStreamId());
        self::assertSame(3, $client->allocateLocalStreamId());
        $client->markPeerStreamId(2);
        self::assertSame(3, $client->getLastClientStreamId());
        self::assertSame(2, $client->getLastServerStreamId());
        self::assertTrue($client->isIdleStream(4));
        self::assertFalse($client->isIdleStream(2));
        self::assertFalse($client->isIdleStream(3));

        $exhausted = new StreamRegistry(Role::Server);
        $exhausted->markLocalStreamId(Frame::MAX_STREAM_ID - 3);
        self::assertSame(Frame::MAX_STREAM_ID - 1, $exhausted->allocateLocalStreamId());
        self::assertNull($exhausted->allocateLocalStreamId());
        self::assertNull($exhausted->nextServerStreamId());

        $clientBoundary = new StreamRegistry(Role::Client);
        $clientBoundary->markLocalStreamId(Frame::MAX_STREAM_ID - 2);
        self::assertSame(Frame::MAX_STREAM_ID, $clientBoundary->allocateLocalStreamId());
        self::assertNull($clientBoundary->allocateLocalStreamId());
        self::assertNull($clientBoundary->peekNextLocalStreamId());
    }

    #[Test]
    public function flowControlTracksSendWindowsAndInitialWindowDelta(): void
    {
        $flow = new FlowControl(new FlowControlConfig(
            localInitialWindowSize: 1000,
            peerInitialWindowSize: 100,
            connectionSendWindow: 1000,
            connectionReceiveWindow: 1000,
        ));
        $stream = new Stream(1, true, 100, 1000);

        self::assertSame(100, $flow->availableSend($stream, 16384));
        self::assertSame(50, $flow->availableSend($stream, 50));
        $flow->consumeSend($stream, 40);
        self::assertSame(60, $stream->sendWindow);
        self::assertSame(960, $flow->connectionSendWindow());
        self::assertTrue($flow->tryAddStreamSendWindow($stream, 10));
        self::assertSame(70, $stream->sendWindow);
        self::assertTrue($flow->tryAddConnectionSendWindow(20));
        self::assertSame(980, $flow->connectionSendWindow());

        $overflow = new Stream(3, true, FlowControl::MAX_WINDOW, 1000);
        self::assertFalse($flow->tryAddStreamSendWindow($overflow, 1));
        $connectionOverflow = new FlowControl(new FlowControlConfig(
            connectionSendWindow: FlowControl::MAX_WINDOW,
        ));
        self::assertFalse($connectionOverflow->tryAddConnectionSendWindow(1));

        $flow->applyPeerInitialWindowSize(80, [$stream]);
        self::assertSame(50, $stream->sendWindow);
        self::assertSame(80, $flow->peerInitialWindowSize());
        $flow->applyPeerInitialWindowSize(180, [$stream]);
        self::assertSame(150, $stream->sendWindow);

        try {
            $flow->applyPeerInitialWindowSize(200, [$overflow]);
            self::fail('Expected ConnectionError');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::FLOW_CONTROL_ERROR, $error->errorCode);
        }
    }

    #[Test]
    public function flowControlEnforcesReceiveWindowsAndCreditThresholds(): void
    {
        $flow = new FlowControl(new FlowControlConfig(
            localInitialWindowSize: 65535,
            peerInitialWindowSize: 65535,
            connectionSendWindow: 65535,
            connectionReceiveWindow: 65535,
            connectionCreditThreshold: 16384,
            connectionCreditLowWatermark: 32767,
            streamCreditThreshold: 16384,
            streamCreditLowWatermark: 32767,
        ));
        $stream = new Stream(1, true, 65535, 65535);

        $flow->receiveConnection(100);
        self::assertSame(65435, $flow->connectionReceiveWindow());

        try {
            $flow->receiveConnection(65436);
            self::fail('Expected connection flow-control error');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::FLOW_CONTROL_ERROR, $error->errorCode);
            self::assertNull($error->streamId);
        }

        self::assertTrue($flow->receiveStream($stream, 100));
        self::assertSame(65435, $stream->receiveWindow);
        self::assertFalse($flow->receiveStream($stream, 65436));
        self::assertSame(65435, $stream->receiveWindow);

        self::assertNull($flow->creditConnection(100));
        self::assertSame(100, $flow->connectionPendingReceiveCredit());
        self::assertNull($flow->creditStream($stream, 100));
        self::assertSame(100, $stream->pendingReceiveCredit);

        self::assertSame(20100, $flow->creditConnection(20000));
        self::assertSame(0, $flow->connectionPendingReceiveCredit());
        self::assertSame(65435 + 20100, $flow->connectionReceiveWindow());
        self::assertSame(20100, $flow->creditStream($stream, 20000));
        self::assertSame(0, $stream->pendingReceiveCredit);

        $lowWatermarkFlow = new FlowControl(new FlowControlConfig(
            connectionReceiveWindow: 32767,
            connectionCreditThreshold: 16384,
            connectionCreditLowWatermark: 32767,
        ));
        self::assertSame(1, $lowWatermarkFlow->creditConnection(1));

        $backpressuredFlow = new FlowControl(new FlowControlConfig());
        self::assertNull($backpressuredFlow->creditConnection(100, false, true));
        self::assertSame(100, $backpressuredFlow->connectionPendingReceiveCredit());
        self::assertSame(100, $backpressuredFlow->flushConnectionReceiveCredit(true, true));
        self::assertSame(0, $backpressuredFlow->connectionPendingReceiveCredit());

        $overflowFlow = new FlowControl(new FlowControlConfig(
            connectionReceiveWindow: FlowControl::MAX_WINDOW - 5,
        ));
        try {
            $overflowFlow->creditConnection(10, true);
            self::fail('Expected connection window overflow');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::FLOW_CONTROL_ERROR, $error->errorCode);
        }

        $streamOverflow = new Stream(3, true, 65535, FlowControl::MAX_WINDOW);
        try {
            $flow->creditStream($streamOverflow, 1, true);
            self::fail('Expected stream window overflow');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::FLOW_CONTROL_ERROR, $error->errorCode);
            self::assertSame(3, $error->streamId);
            self::assertTrue($error->streamError);
            self::assertSame(0, $streamOverflow->pendingReceiveCredit);
        }
    }

    #[Test]
    public function flowControlTracksWithheldStreamCreditLedger(): void
    {
        $flow = new FlowControl(new FlowControlConfig());
        $flow->withholdStreamCredit(1, 100);
        $flow->withholdStreamCredit(1, 20);
        self::assertSame(120, $flow->withheldStreamCreditFor(1));
        self::assertSame([1 => 120], $flow->withheldStreamCredits());

        self::assertSame(40, $flow->releaseStreamCredit(1, 40));
        self::assertSame(80, $flow->withheldStreamCreditFor(1));
        self::assertSame(80, $flow->releaseStreamCredit(1, 500));
        self::assertSame(0, $flow->releaseStreamCredit(1, 1));
        self::assertSame([], $flow->withheldStreamCredits());

        $flow->withholdStreamCredit(3, 30);
        self::assertSame(30, $flow->clearStreamCredit(3));
        self::assertSame(0, $flow->clearStreamCredit(3));
        $flow->withholdStreamCredit(5, 10);
        $flow->clearWithheldStreamCredits();
        self::assertSame([], $flow->withheldStreamCredits());
    }

    #[Test]
    public function connectionCoreAppliesLocalStandardOverridesToFlowControl(): void
    {
        $core = new ConnectionCore(
            Role::Server,
            new Settings(maxConcurrentStreams: 5),
            [Settings::INITIAL_WINDOW_SIZE => 4096],
            flowConfig: new FlowControlConfig(
                localInitialWindowSize: 4096,
                peerInitialWindowSize: 1234,
                connectionSendWindow: 4321,
                connectionReceiveWindow: 7777,
            ),
            initialPeerSettings: new Settings(maxConcurrentStreams: 99),
        );

        self::assertSame(4096, $core->settings->local()->initialWindowSize);
        self::assertSame(99, $core->settings->peer()->maxConcurrentStreams);
        self::assertSame(4096, $core->flow->localInitialWindowSize());
        self::assertSame(1234, $core->flow->peerInitialWindowSize());
        self::assertSame(4321, $core->flow->connectionSendWindow());
        self::assertSame(7777, $core->flow->connectionReceiveWindow());
        self::assertTrue($core->role->isServer());
    }
}
