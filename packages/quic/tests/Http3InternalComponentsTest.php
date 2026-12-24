<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Priority;
use Renesans\Quic\Http3\Http3Push;
use Renesans\Quic\Http3\Internal\Http3HeaderSupport;
use Renesans\Quic\Http3\Internal\Http3PushManager;
use Renesans\Quic\Http3\Internal\Http3QpackController;
use Renesans\Quic\Http3\Internal\Http3WriteScheduler;
use Renesans\Quic\Http3\Internal\VarIntReader;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\VarInt;

final class Http3InternalComponentsTest extends TestCase
{
    #[Test]
    public function headerSupportNormalizesRegularHeadersAndPriority(): void
    {
        self::assertSame([], Http3HeaderSupport::normalize([]));
        self::assertSame(
            [['x-a', '1'], ['x-b', '2'], ['x-b', '3']],
            Http3HeaderSupport::normalize(['x-a' => '1', 'x-b' => ['2', '3']]),
        );
        self::assertSame(
            [['x-a', '1'], ['x-b', '2']],
            Http3HeaderSupport::normalize([['x-a', '1'], ['x-b', '2']]),
        );
        self::assertSame(
            [[':status', '200'], ['x', '1']],
            Http3HeaderSupport::normalize([':status' => '200', 'x' => '1']),
        );

        foreach ([
            'Invalid HTTP/3 header pair' => static fn (): array => Http3HeaderSupport::normalize([['only-one']]),
            'HTTP/3 header name must be a string' => static fn (): array => Http3HeaderSupport::normalize([1 => 'value', 'x' => 'v']),
            'HTTP/3 header value must be a string' => static fn (): array => Http3HeaderSupport::normalize(['x' => 1]),
        ] as $message => $callable) {
            try {
                $callable();
                self::fail('Expected header normalization failure: ' . $message);
            } catch (Http3Exception $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        $pairs = [[':status', '200'], ['x-a', '1'], ['x-b', '2']];
        self::assertSame([['x-a', '1'], ['x-b', '2']], Http3HeaderSupport::regular($pairs));
        self::assertNull(Http3HeaderSupport::priorityFromPairs($pairs));
        $priority = Http3HeaderSupport::priorityFromPairs([['Priority', 'u=1, i']]);
        self::assertNotNull($priority);
        self::assertSame(1, $priority->urgency);
        self::assertTrue($priority->incremental);
    }

    #[Test]
    public function varIntReaderHandlesPartialBuffersAndFrames(): void
    {
        $consumed = 99;
        self::assertNull(VarIntReader::tryRead('', 0, $consumed));
        self::assertSame(0, $consumed);

        $encoded = VarInt::encode(100);
        self::assertNull(VarIntReader::tryRead($encoded[0], 0, $consumed));
        self::assertSame(0, $consumed);

        $buffer = "\x00" . $encoded;
        $consumed = 0;
        self::assertSame(100, VarIntReader::tryRead($buffer, 1, $consumed));
        self::assertSame(\strlen($encoded), $consumed);

        self::assertSame(321, VarIntReader::decodeSingle(VarInt::encode(321), 'TEST'));

        try {
            VarIntReader::decodeSingle('', 'TEST');
            self::fail('Expected malformed frame error');
        } catch (Http3Exception $exception) {
            self::assertSame('Malformed HTTP/3 TEST frame', $exception->getMessage());
        }

        try {
            VarIntReader::decodeSingle(VarInt::encode(1) . 'x', 'TEST');
            self::fail('Expected trailing bytes error');
        } catch (Http3Exception $exception) {
            self::assertSame('Trailing bytes in HTTP/3 TEST frame', $exception->getMessage());
        }
    }

    #[Test]
    public function writeSchedulerQueuesAndReordersByPriority(): void
    {
        $writes = new Http3WriteScheduler();
        self::assertSame(['urgency' => 3, 'incremental' => false], $writes->priority(0)->toArray());

        $writes->setPriority(4, new Http3Priority(0, true));
        $writes->setPriority(8, new Http3Priority(0, false));
        $writes->setPriority(12, new Http3Priority(0, true));

        self::assertSame(0, $writes->queue(4, 'a', false)->urgency);
        $writes->queue(0, 'default', false);
        $writes->queue(12, 'c', false);
        $writes->queue(8, 'b', true);
        $writes->queue(4, 'a2', true);

        self::assertSame([8, 4, 12, 4, 0], $writes->pendingStreamIds());
        self::assertTrue($writes->queue(4, 'x', false)->incremental);

        $writes->setPriority(8, new Http3Priority(4, false));
        self::assertSame([4, 12, 4, 4, 0, 8], $writes->pendingStreamIds());

        $writes->recordPriority(16, new Http3Priority(1, true));
        self::assertSame(1, $writes->priority(16)->urgency);

        $entries = $writes->drain();
        self::assertCount(6, $entries);
        self::assertSame(4, $entries[0]['streamId']);
        self::assertSame([], $writes->pendingStreamIds());
    }

    #[Test]
    public function pushManagerTracksPromiseResponseCancellationAndPendingStreams(): void
    {
        $manager = new Http3PushManager(100);
        self::assertSame(100, $manager->localMaxPushId());
        self::assertNull($manager->peerMaxPushId());
        self::assertFalse($manager->canSendPush());
        self::assertSame(0, $manager->allocatePushId());
        self::assertSame(1, $manager->nextPushId());
        $manager->setPeerMaxPushId(0);
        self::assertFalse($manager->canSendPush());
        self::assertTrue($manager->hasSentMaxPushId() === false);
        $manager->markLocalMaxPushId(50);
        self::assertSame(50, $manager->localMaxPushId());
        self::assertTrue($manager->hasSentMaxPushId());

        $promiseEvents = [];
        $responseEvents = [];
        $manager->onPushPromise(static function (Http3Push $push) use (&$promiseEvents): void {
            $promiseEvents[] = $push->pushId;
        });
        $manager->onPush(static function (Http3Push $push) use (&$responseEvents): void {
            $responseEvents[] = $push->status;
        });

        $manager->bufferPendingPushStream(7, 0, 'early', true);
        $validHeaders = [
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'localhost'],
            [':path', '/asset'],
            ['priority', 'u=2'],
        ];
        $pending = $manager->applyPushPromise(4, 0, $validHeaders);
        self::assertNotNull($pending);
        self::assertSame(7, $pending['streamId']);
        self::assertSame(0, $pending['pushId']);
        self::assertSame('early', $pending['data']);
        self::assertTrue($pending['fin']);
        self::assertSame([0], $promiseEvents);
        self::assertTrue($manager->isPushIdPromised(0));
        self::assertSame(1, $manager->nextPushId());
        $push = $manager->push(0);
        self::assertNotNull($push);
        self::assertSame(2, $push->priority?->urgency);
        self::assertSame('GET', $push->method);
        self::assertSame('https', $push->scheme);
        self::assertSame([['priority', 'u=2']], $push->requestHeaders);

        $bound = $manager->bindPushStream(7, 0);
        self::assertNotNull($bound);
        self::assertSame(7, $bound->streamId);
        self::assertSame(0, $manager->pushIdForStream(7));
        self::assertSame(7, $manager->pushStreamId(0));
        self::assertSame($bound, $manager->bindPushStream(7, 0));

        $manager->applyPushHeaders(0, [[':status', '200'], ['x-test', 'ok']]);
        self::assertSame(200, $bound->status);
        self::assertSame([['x-test', 'ok']], $bound->responseHeaders);
        self::assertTrue($bound->headersReceived);
        self::assertSame([200], $responseEvents);

        try {
            $manager->bindPushStream(8, 0);
            self::fail('Expected duplicate push stream binding error');
        } catch (Http3Exception $exception) {
            self::assertSame('Push ID used by multiple HTTP/3 push streams', $exception->getMessage());
        }

        try {
            $manager->applyPushHeaders(0, [['x-test', 'no-status']]);
            self::fail('Expected invalid push response status');
        } catch (Http3Exception $exception) {
            self::assertSame('HTTP/3 push response has no valid :status', $exception->getMessage());
        }

        try {
            $manager->applyPushPromise(4, 0, $validHeaders);
            self::fail('Expected duplicate push ID error');
        } catch (Http3Exception $exception) {
            self::assertSame('Duplicate HTTP/3 push ID', $exception->getMessage());
        }

        foreach ([
            'HTTP/3 PUSH_PROMISE must not contain :status' => [[':status', '200'], [':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/']],
            'Missing HTTP/3 PUSH_PROMISE pseudo-header: :path' => [[':method', 'GET'], [':scheme', 'https'], [':authority', 'a']],
        ] as $message => $headers) {
            try {
                $manager->applyPushPromise(4, 9, $headers);
                self::fail('Expected push promise validation error: ' . $message);
            } catch (Http3Exception $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        self::assertSame(7, $manager->markClientCancelled(0, 42));
        self::assertTrue($manager->push(0)?->cancelled === true);
        self::assertSame(42, $manager->push(0)->cancelErrorCode);
        self::assertNull($manager->markClientCancelled(999, 42));
        self::assertNull($manager->bindPushStream(7, 0));
        $manager->applyPushHeaders(0, [[':status', '500']]);
        self::assertSame(200, $manager->push(0)?->status);

        self::assertSame(7, $manager->markServerPushCancelled(0, 7));

        try {
            $manager->markServerPushCancelled(999, 7);
            self::fail('Expected unknown push cancellation error');
        } catch (Http3Exception $exception) {
            self::assertSame('CANCEL_PUSH references an unknown push ID', $exception->getMessage());
        }

        $other = new Http3PushManager();
        $other->bufferPendingPushStream(1, 3, 'a', false);
        try {
            $other->bufferPendingPushStream(2, 3, 'b', false);
            self::fail('Expected pending push stream conflict');
        } catch (Http3Exception $exception) {
            self::assertSame('Push ID used by multiple HTTP/3 push streams', $exception->getMessage());
        }

        $other->registerPushStream(5, 3);
        self::assertSame(3, $other->pushIdForStream(5));
        $other->markStreamPushCancelled(5, 9);

        try {
            $other->registerPushStream(6, 3);
            self::fail('Expected duplicate push stream registration error');
        } catch (Http3Exception $exception) {
            self::assertSame('Duplicate HTTP/3 push stream', $exception->getMessage());
        }
    }

    #[Test]
    public function pushManagerRecordsOutgoingPushAndReplaysCallbacks(): void
    {
        $manager = new Http3PushManager();
        $manager->recordOutgoingPush(
            2,
            4,
            'GET',
            '/pushed',
            'localhost',
            'https',
            [[':method', 'GET'], ['x-req', '1']],
            new Http3Priority(1, true),
            11,
            201,
            [['x-res', '2']],
            'body',
            true,
        );

        $push = $manager->push(2);
        self::assertNotNull($push);
        self::assertTrue($push->promiseReceived);
        self::assertSame(11, $push->streamId);
        self::assertSame(201, $push->status);
        self::assertSame('body', $push->body);
        self::assertTrue($push->finished);
        self::assertSame(2, $manager->pushIdForStream(11));
        self::assertSame(11, $manager->pushStreamId(2));
        self::assertSame(2, $manager->pushes()[2]->pushId);
        self::assertSame(0, $manager->nextPushId());

        $seen = [];
        $manager->onPushPromise(static function (Http3Push $candidate) use (&$seen): void {
            $seen[] = $candidate->pushId;
        });
        self::assertSame([2], $seen);

        $manager->applyPushHeaders(2, [[':status', '204']]);
        $replayed = [];
        $manager->onPush(static function (Http3Push $candidate) use (&$replayed): void {
            $replayed[] = $candidate->status;
        });
        self::assertSame([204], $replayed);
    }

    #[Test]
    public function qpackControllerRoundTripsLiteralHeaders(): void
    {
        $ignored = [];
        $controller = new Http3QpackController(
            QuicConnection::client(insecure: true),
            0,
            static function (int $streamId) use (&$ignored): void {
                $ignored[] = $streamId;
            },
        );

        $pairs = [
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'localhost'],
            [':path', '/resource'],
            ['x-custom', 'value'],
        ];
        $block = $controller->encodeHeaderSection($pairs, []);
        self::assertSame($pairs, $controller->decodeHeaderSection(0, $block, 'headers'));

        $controller->setPeerMaxTableCapacity(0);
        $controller->feedDecoderStream('', []);
        self::assertSame([], $controller->feedEncoderStream(''));
        self::assertSame([], $ignored);

        $fresh = new Http3QpackController(
            QuicConnection::client(insecure: true),
            0,
            static function (int $streamId) use (&$ignored): void {
                $ignored[] = $streamId;
            },
        );
        $fresh->cancelStream(0);
        self::assertSame([], $ignored);
    }
}
