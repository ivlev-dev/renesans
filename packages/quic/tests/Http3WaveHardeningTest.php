<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\CapsuleDecoder;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3ErrorCode;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3FrameCodec;
use Renesans\Quic\Http3\Http3FrameParser;
use Renesans\Quic\Http3\Http3FrameType;
use Renesans\Quic\Http3\Http3Priority;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\Http3\Http3Response;
use Renesans\Quic\Http3\Http3Setting;
use Renesans\Quic\Http3\Http3Settings;
use Renesans\Quic\Http3\Internal\Http3PushManager;
use Renesans\Quic\Http3\QPack;
use Renesans\Quic\Http3\QPackBlockedException;
use Renesans\Quic\Http3\QPackDecoder;
use Renesans\Quic\Http3\QPackEncoder;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Renesans\Quic\WebTransport\WebTransportSession;
use Renesans\Quic\WebTransport\WebTransportStream;

final class Http3WaveHardeningTest extends TestCase
{
    #[Test]
    public function qpackEncoderProtectsOutstandingReferencesAndUsesRealStreamIds(): void
    {
        $encoder = new QPackEncoder(100, false, 1);
        $decoder = new QPackDecoder(100, 1);

        $stream4 = $encoder->encode([['a0', 'v0']], 4);
        self::assertTrue($encoder->isStreamBlocked(4));
        self::assertSame(1, $encoder->blockedStreamCount());
        $instructions = $encoder->takeEncoderInstructions();
        self::assertNotSame('', $instructions);

        try {
            $decoder->decode($stream4, 4);
            self::fail('First section must be blocked until acknowledged');
        } catch (QPackBlockedException $exception) {
            self::assertSame(4, $exception->streamId);
        }

        $stream8 = $encoder->encode([['b0', 'v1']], 8);
        $instructions8 = $encoder->takeEncoderInstructions();

        $stream12 = $encoder->encode([['c0', 'v2']], 12);
        $instructions12 = $encoder->takeEncoderInstructions();
        $decoder->feedEncoderStream($instructions . $instructions8 . $instructions12);

        self::assertTrue($encoder->table()->has(0));
        self::assertSame([['a0', 'v0']], $decoder->decode($stream4, 4));
        $encoder->feedDecoderStream($decoder->takeDecoderInstructions());
        self::assertSame(0, $encoder->blockedStreamCount());
        self::assertSame([['c0', 'v2']], $decoder->decode($stream12, 12));
        self::assertNotSame('', $stream8);
    }

    #[Test]
    public function qpackDecoderEnforcesBlockedLimitsBuffersAndErrorCodes(): void
    {
        $encoder = new QPackEncoder(4096, false, 2);
        $decoder = new QPackDecoder(4096, 1);

        $blockA = $encoder->encode([['x-a', 'value-a']], 4);
        $blockB = $encoder->encode([['x-b', 'value-b']], 8);

        try {
            $decoder->decode($blockA, 4);
            self::fail('Decoder must block on missing dynamic entry');
        } catch (QPackBlockedException) {
            $this->addToAssertionCount(1);
        }

        try {
            $decoder->decode($blockB, 8);
            self::fail('Second blocked stream must exceed advertised blocked stream limit');
        } catch (Http3Exception $exception) {
            self::assertSame(Http3ErrorCode::QPACK_DECOMPRESSION_FAILED, $exception->errorCode());
        }

        $limited = new QPackDecoder(4096, 4, 16, 8);

        try {
            $limited->feedEncoderStream("\x20\x80\x80\x80\x80\x80\x80\x80\x80\x80");
            self::fail('Encoder stream buffer overflow must fail');
        } catch (Http3Exception $exception) {
            self::assertSame(Http3ErrorCode::QPACK_ENCODER_STREAM_ERROR, $exception->errorCode());
        }

        $capacityDecoder = new QPackDecoder(64);

        try {
            $capacityDecoder->feedEncoderStream(QPack::encodeInt(65, 5, 0x20));
            self::fail('Capacity above negotiated maximum must fail');
        } catch (Http3Exception $exception) {
            self::assertSame(Http3ErrorCode::QPACK_ENCODER_STREAM_ERROR, $exception->errorCode());
        }

        $qpackEncoder = new QPackEncoder(0);

        try {
            $qpackEncoder->feedDecoderStream(\str_repeat("\x80", 65_537));
            self::fail('Decoder stream buffer overflow must fail');
        } catch (Http3Exception $exception) {
            self::assertSame(Http3ErrorCode::QPACK_DECODER_STREAM_ERROR, $exception->errorCode());
        }

        try {
            $offset = 0;
            QPack::decodeIntFromByte("\xff\xff\xff\xff\xff\xff\xff\xff\xff\xff", $offset, 8, 0xFF);
            self::fail('Overflowing QPACK integer must fail');
        } catch (Http3Exception $exception) {
            self::assertSame(Http3ErrorCode::QPACK_DECOMPRESSION_FAILED, $exception->errorCode());
        }
    }

    #[Test]
    public function http3EnforcesSettingsCriticalStreamsAndFrameTypes(): void
    {
        [$client, $server, $h3, $control] = $this->rawClientWithServer();
        $client->writeStream(
            $control,
            Http3FrameCodec::encodeFrame(Http3FrameType::SETTINGS, Http3Settings::encode([])),
            false,
        );
        $this->pump($client, $server);
        self::assertTrue($server->isClosed());
        self::assertSame(Http3ErrorCode::H3_FRAME_UNEXPECTED, $server->closeErrorCode());

        [$client, $server, $h3, $control] = $this->rawClientWithServer();
        $second = $client->openUnidirectionalStream();
        $client->writeStream($second, VarInt::encode(0x00), true);
        $this->pump($client, $server);
        self::assertTrue($server->isClosed());
        self::assertSame(Http3ErrorCode::H3_STREAM_CREATION_ERROR, $server->closeErrorCode());

        [$client, $server, $h3, $control] = $this->rawClientWithServer();
        $encoder = $client->openUnidirectionalStream();
        $client->writeStream($encoder, VarInt::encode(0x02), false);
        $this->pump($client, $server);
        $duplicateEncoder = $client->openUnidirectionalStream();
        $client->writeStream($duplicateEncoder, VarInt::encode(0x02), false);
        $this->pump($client, $server);
        self::assertTrue($server->isClosed());
        self::assertSame(Http3ErrorCode::H3_STREAM_CREATION_ERROR, $server->closeErrorCode());

        [$client, $server, $h3, $control] = $this->rawClientWithServer();
        $client->writeStream($control, '', true);
        $this->pump($client, $server);
        self::assertTrue($server->isClosed());
        self::assertSame(Http3ErrorCode::H3_CLOSED_CRITICAL_STREAM, $server->closeErrorCode());

        [$client, $server, $h3, $control] = $this->rawClientWithServer();
        $request = $client->openBidirectionalStream();
        $client->writeStream($request, Http3FrameCodec::encodeFrame(Http3FrameType::SETTINGS, ''), true);
        $this->pump($client, $server);
        self::assertTrue($server->isClosed());
        self::assertSame(Http3ErrorCode::H3_FRAME_UNEXPECTED, $server->closeErrorCode());

        [$client, $server, $h3, $control] = $this->rawClientWithServer();
        $request = $client->openBidirectionalStream();
        $client->writeStream($request, Http3FrameCodec::encodeFrame(Http3FrameType::DATA, 'early'), true);
        $this->pump($client, $server);
        self::assertTrue($server->isClosed());
        self::assertSame(Http3ErrorCode::H3_FRAME_UNEXPECTED, $server->closeErrorCode());

        [$client, $server, $h3, $control] = $this->rawClientWithServer();
        $client->writeStream(
            $control,
            Http3FrameCodec::encodeFrame(Http3FrameType::CANCEL_PUSH, VarInt::encode(5)),
            false,
        );
        $this->pump($client, $server);
        self::assertTrue($server->isClosed());
        self::assertSame(Http3ErrorCode::H3_ID_ERROR, $server->closeErrorCode());
    }

    #[Test]
    public function http3RequiresSettingsFirstOnControlStream(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $h3 = new Http3Connection($server, true);
        $this->pump($client, $server, $client->start());
        $control = $client->openUnidirectionalStream();
        $client->writeStream(
            $control,
            VarInt::encode(0x00) . Http3FrameCodec::encodeFrame(Http3FrameType::GOAWAY, VarInt::encode(0) . VarInt::encode(0)),
            false,
        );
        $this->pump($client, $server);
        self::assertTrue($server->isClosed());
        self::assertSame(Http3ErrorCode::H3_MISSING_SETTINGS, $server->closeErrorCode());
    }

    #[Test]
    public function http3RejectsInvalidGoAwayAndEncoderStreamErrors(): void
    {
        [$clientQuic, $serverQuic] = $this->h3Pair();
        $client = new Http3Connection($clientQuic, false);
        $server = new Http3Connection($serverQuic, true);
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $server->onRequest(static function (Http3Request $request): void {
        });

        $serverQuic->writeStream(
            3,
            Http3FrameCodec::encodeFrame(Http3FrameType::GOAWAY, VarInt::encode(2) . VarInt::encode(0)),
            false,
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientQuic->isClosed());
        self::assertSame(Http3ErrorCode::H3_ID_ERROR, $clientQuic->closeErrorCode());

        $settings = [
            Http3Setting::QPACK_MAX_TABLE_CAPACITY => 64,
            Http3Setting::QPACK_BLOCKED_STREAMS => 1,
        ];
        [$rawClient, $rawServer, $h3, $control] = $this->rawClientWithServer($settings);
        $encoder = $rawClient->openUnidirectionalStream();
        $rawClient->writeStream(
            $encoder,
            VarInt::encode(0x02) . QPack::encodeInt(65, 5, 0x20),
            false,
        );
        $this->pump($rawClient, $rawServer);
        self::assertTrue($rawServer->isClosed());
        self::assertSame(Http3ErrorCode::QPACK_ENCODER_STREAM_ERROR, $rawServer->closeErrorCode());
    }

    #[Test]
    public function http3ValidatesFieldSectionsContentLengthAndResetsStreams(): void
    {
        [$client, $server, $h3, $control] = $this->rawClientWithServer();

        $invalidHeaders = [
            [[':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/'], ['X-Test', '1']],
            [[':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/'], ['x-test', "bad\r\n"]],
            [['x-test', '1'], [':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/']],
            [[':method', 'GET'], [':method', 'POST'], [':scheme', 'https'], [':authority', 'a'], [':path', '/']],
            [[':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/'], [':unknown', 'x']],
            [[':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/'], ['connection', 'close']],
            [[':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/'], ['te', 'gzip']],
            [[':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/'], ['content-length', '1'], ['content-length', '1']],
            [[':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/'], ['content-length', 'abc']],
        ];

        foreach ($invalidHeaders as $headers) {
            $streamId = $client->openBidirectionalStream();
            $frame = Http3FrameCodec::encodeFrame(
                Http3FrameType::HEADERS,
                QPack::encodeLiteralSection($headers),
            );
            $client->writeStream($streamId, $frame, true);
            $this->pump($client, $server);
            self::assertTrue($server->isStreamReset($streamId), 'Invalid field section must reset stream #' . $streamId . ' ' . \json_encode($headers));
            self::assertFalse($server->isClosed(), 'Malformed message is a stream error');
        }

        $streamId = $client->openBidirectionalStream();
        $headers = QPack::encodeLiteralSection([
            [':method', 'POST'],
            [':scheme', 'https'],
            [':authority', 'a'],
            [':path', '/'],
            ['content-length', '5'],
        ]);
        $client->writeStream(
            $streamId,
            Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, $headers)
                . Http3FrameCodec::encodeFrame(Http3FrameType::DATA, 'abc'),
            true,
        );
        $this->pump($client, $server);
        self::assertTrue($server->isStreamReset($streamId));
        self::assertFalse($server->isClosed());
    }

    #[Test]
    public function http3RejectsMalformedResponsesAndForbiddenFrameTypes(): void
    {
        [$clientQuic, $serverQuic] = $this->h3Pair();
        $client = new Http3Connection($clientQuic, false);
        $server = new Http3Connection($serverQuic, true);
        $requests = [];
        $server->onRequest(static function (Http3Request $request) use (&$requests): void {
            $requests[] = $request;
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $streamId = $client->request('GET', '/bad', [], '', true, null, null, 'example.test');
        $this->pump($clientQuic, $serverQuic);
        self::assertCount(1, $requests);

        $serverQuic->writeStream(
            $streamId,
            Http3FrameCodec::encodeFrame(
                Http3FrameType::HEADERS,
                QPack::encodeLiteralSection([[':status', '101'], ['x-test', 'ok']]),
            ),
            true,
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientQuic->isStreamReset($streamId));
        self::assertFalse($clientQuic->isClosed());

        $requestStream = $client->openBidirectionalStream();
        $clientQuic->writeStream(
            $requestStream,
            Http3FrameCodec::encodeFrame(Http3FrameType::GOAWAY, VarInt::encode(0) . VarInt::encode(0)),
            true,
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($serverQuic->isClosed());
        self::assertSame(Http3ErrorCode::H3_FRAME_UNEXPECTED, $serverQuic->closeErrorCode());
    }

    #[Test]
    public function http3HandlesTrailersAndInterimResponses(): void
    {
        [$clientQuic, $serverQuic] = $this->h3Pair();
        $client = new Http3Connection($clientQuic, false);
        $server = new Http3Connection($serverQuic, true);
        $serverRequest = null;
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverRequest): void {
            $serverRequest = $request;
            $server->respond($request->streamId, 103, [], '', false);
            $server->respond($request->streamId, 200, ['x-test' => 'ok'], 'hello', false);
        });

        $responses = [];
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $streamId = $client->request(
            'POST',
            '/trailers',
            [],
            'payload',
            false,
            null,
            static function (Http3Response $response) use (&$responses): void {
                $responses[] = $response;
            },
            'example.test',
        );
        $clientQuic->writeStream(
            $streamId,
            Http3FrameCodec::encodeFrame(
                Http3FrameType::HEADERS,
                QPack::encodeLiteralSection([['x-trailer', 'done']]),
            ),
            true,
        );
        $this->pump($clientQuic, $serverQuic);
        $serverQuic->writeStream(
            $streamId,
            Http3FrameCodec::encodeFrame(
                Http3FrameType::HEADERS,
                QPack::encodeLiteralSection([['x-response-trailer', 'end']]),
            ),
            true,
        );
        $this->pump($clientQuic, $serverQuic);

        self::assertInstanceOf(Http3Request::class, $serverRequest);
        self::assertSame([['x-trailer', 'done']], $serverRequest->trailers);
        self::assertCount(1, $responses);
        self::assertSame(200, $responses[0]->status);
        self::assertSame('hello', $responses[0]->body);
        self::assertSame([['x-response-trailer', 'end']], $responses[0]->trailers);
    }

    #[Test]
    public function http3EnforcesMaxFieldSectionSize(): void
    {
        [$client, $server, $h3, $control] = $this->rawClientWithServer([
            Http3Setting::MAX_FIELD_SECTION_SIZE => 64,
        ]);

        $streamId = $client->openBidirectionalStream();
        $headers = QPack::encodeLiteralSection([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', \str_repeat('a', 64)],
            [':path', '/'],
        ]);
        $client->writeStream($streamId, Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, $headers), true);
        $this->pump($client, $server);
        self::assertTrue($server->isClosed());
        self::assertSame(Http3ErrorCode::H3_EXCESSIVE_LOAD, $server->closeErrorCode());
    }

    #[Test]
    public function webTransportEnforcesReceiveFlowControlAndCapsuleValidation(): void
    {
        [$clientQuic, $serverQuic] = $this->h3Pair();
        $serverSettings = [
            Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_ENABLED => 1,
            Http3Setting::WT_INITIAL_MAX_DATA => 4,
            Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 1,
            Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 1,
        ];
        $server = new Http3Connection($serverQuic, true, $serverSettings);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession): void {
            $serverSession = $server->acceptWebTransport($request);
        });
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $clientSession = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientSession->isEstablished());
        self::assertInstanceOf(WebTransportSession::class, $serverSession);

        $streamId = $clientQuic->openBidirectionalStream();
        $clientQuic->writeStream(
            $streamId,
            VarInt::encode(0x41) . VarInt::encode($clientSession->sessionId) . '12345',
            true,
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($serverSession->isClosed());
        self::assertTrue($clientSession->isClosed());
        self::assertFalse($clientQuic->isClosed());
        self::assertFalse($serverQuic->isClosed());

        [$clientQuic2, $serverQuic2] = $this->h3Pair();
        $server2 = new Http3Connection($serverQuic2, true, $serverSettings);
        $client2 = new Http3Connection($clientQuic2, false);
        $serverSession2 = null;
        $server2->onRequest(static function (Http3Request $request) use ($server2, &$serverSession2): void {
            $serverSession2 = $server2->acceptWebTransport($request);
        });
        $this->pump($clientQuic2, $serverQuic2, $clientQuic2->start());
        $session2 = $client2->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic2, $serverQuic2);
        self::assertInstanceOf(WebTransportSession::class, $serverSession2);
        $server2->sendWebTransportCapsule($serverSession2->sessionId, WebTransportCapsule::MAX_DATA, VarInt::encode(1));
        $this->pump($clientQuic2, $serverQuic2);
        self::assertTrue($session2->isClosed());
        self::assertTrue($serverSession2->isClosed());
        self::assertFalse($clientQuic2->isClosed());

        [$clientQuic3, $serverQuic3] = $this->h3Pair();
        $server3 = new Http3Connection($serverQuic3, true, [
            Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_ENABLED => 1,
            Http3Setting::WT_INITIAL_MAX_DATA => 1024,
            Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 1,
            Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 1,
        ]);
        $client3 = new Http3Connection($clientQuic3, false);
        $serverSession3 = null;
        $server3->onRequest(static function (Http3Request $request) use ($server3, &$serverSession3): void {
            $serverSession3 = $server3->acceptWebTransport($request);
        });
        $this->pump($clientQuic3, $serverQuic3, $clientQuic3->start());
        $session3 = $client3->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic3, $serverQuic3);
        self::assertInstanceOf(WebTransportSession::class, $serverSession3);

        $first = $clientQuic3->openBidirectionalStream();
        $clientQuic3->writeStream($first, VarInt::encode(0x41) . VarInt::encode($session3->sessionId) . 'a', true);
        $this->pump($clientQuic3, $serverQuic3);
        self::assertFalse($serverSession3->isClosed());

        $second = $clientQuic3->openBidirectionalStream();
        $clientQuic3->writeStream($second, VarInt::encode(0x41) . VarInt::encode($session3->sessionId) . 'b', true);
        $this->pump($clientQuic3, $serverQuic3);
        self::assertTrue($serverSession3->isClosed());

        [$clientQuic4, $serverQuic4] = $this->h3Pair();
        $server4 = new Http3Connection($serverQuic4, true, $serverSettings);
        $client4 = new Http3Connection($clientQuic4, false);
        $serverSession4 = null;
        $server4->onRequest(static function (Http3Request $request) use ($server4, &$serverSession4): void {
            $serverSession4 = $server4->acceptWebTransport($request);
        });
        $this->pump($clientQuic4, $serverQuic4, $clientQuic4->start());
        $session4 = $client4->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic4, $serverQuic4);
        self::assertInstanceOf(WebTransportSession::class, $serverSession4);
        $server4->sendWebTransportCapsule(
            $serverSession4->sessionId,
            WebTransportCapsule::MAX_STREAM_DATA,
            VarInt::encode(0) . VarInt::encode(100),
        );
        $this->pump($clientQuic4, $serverQuic4);
        self::assertTrue($session4->isClosed());
        self::assertTrue($serverSession4->isClosed());
    }

    #[Test]
    public function webTransportDrainCloseAndErrorMappingFollowDraft17(): void
    {
        self::assertSame(WebTransportCapsule::WT_APPLICATION_ERROR_FIRST, WebTransportCapsule::applicationToHttpCode(0));
        self::assertSame(WebTransportCapsule::WT_APPLICATION_ERROR_LAST, WebTransportCapsule::applicationToHttpCode(0xffffffff));
        self::assertSame(0, WebTransportCapsule::httpToApplicationCode(WebTransportCapsule::WT_APPLICATION_ERROR_FIRST));
        self::assertSame(0xffffffff, WebTransportCapsule::httpToApplicationCode(WebTransportCapsule::WT_APPLICATION_ERROR_LAST));
        self::assertNull(WebTransportCapsule::httpToApplicationCode(0x1234));

        $n = \intdiv(
            WebTransportCapsule::WT_APPLICATION_ERROR_FIRST - 0x21 + 0x1e,
            0x1f,
        );
        $reserved = 0x1f * $n + 0x21;
        self::assertGreaterThanOrEqual(WebTransportCapsule::WT_APPLICATION_ERROR_FIRST, $reserved);
        self::assertLessThanOrEqual(WebTransportCapsule::WT_APPLICATION_ERROR_LAST, $reserved);
        self::assertNull(WebTransportCapsule::httpToApplicationCode($reserved));

        [$clientQuic, $serverQuic] = $this->h3Pair();
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession): void {
            $serverSession = $server->acceptWebTransport($request);
        });
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $clientSession = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        self::assertInstanceOf(WebTransportSession::class, $serverSession);

        $serverSession->drain();
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientSession->isDraining());
        self::assertNull($clientSession->drainErrorCode());
        self::assertSame('', $clientSession->drainReason());

        $server->sendWebTransportCapsule($serverSession->sessionId, WebTransportCapsule::DRAIN_SESSION, 'bad');
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientSession->isClosed());
        self::assertTrue($serverSession->isClosed());

        [$clientQuic2, $serverQuic2] = $this->h3Pair();
        $server2 = new Http3Connection($serverQuic2, true);
        $client2 = new Http3Connection($clientQuic2, false);
        $serverSession2 = null;
        $server2->onRequest(static function (Http3Request $request) use ($server2, &$serverSession2): void {
            $serverSession2 = $server2->acceptWebTransport($request);
        });
        $this->pump($clientQuic2, $serverQuic2, $clientQuic2->start());
        $clientSession2 = $client2->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic2, $serverQuic2);
        self::assertInstanceOf(WebTransportSession::class, $serverSession2);
        $closedStream = $clientSession2->openBidirectionalStream();
        $clientSession2->close(1, \str_repeat('é', 600));
        $this->pump($clientQuic2, $serverQuic2);
        self::assertTrue($serverSession2->isClosed());
        self::assertSame(1, $serverSession2->closeErrorCode());
        self::assertLessThanOrEqual(1024, \strlen($serverSession2->closeReason()));
        self::assertSame(1, \preg_match('//u', $serverSession2->closeReason()));

        foreach ([
            static fn () => $closedStream->write('after-close'),
            static fn () => $clientSession2->sendDatagram('after-close'),
        ] as $operation) {
            try {
                $operation();
                self::fail('Operation after session close must fail');
            } catch (Http3Exception) {
                $this->addToAssertionCount(1);
            }
        }

        [$clientQuic3, $serverQuic3] = $this->h3Pair();
        $server3 = new Http3Connection($serverQuic3, true);
        $client3 = new Http3Connection($clientQuic3, false);
        $serverSession3 = null;
        $server3->onRequest(static function (Http3Request $request) use ($server3, &$serverSession3): void {
            $serverSession3 = $server3->acceptWebTransport($request);
        });
        $this->pump($clientQuic3, $serverQuic3, $clientQuic3->start());
        $clientSession3 = $client3->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic3, $serverQuic3);
        self::assertInstanceOf(WebTransportSession::class, $serverSession3);
        $server3->sendWebTransportCapsule($serverSession3->sessionId, WebTransportCapsule::CLOSE_SESSION, 'ab');
        $this->pump($clientQuic3, $serverQuic3);
        self::assertTrue($clientSession3->isClosed());
        self::assertTrue($serverSession3->isClosed());
        self::assertFalse($clientQuic3->isClosed());
    }

    #[Test]
    public function webTransportMapsStreamResetCodesAndConcurrentSessions(): void
    {
        [$clientQuic, $serverQuic] = $this->h3Pair();
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $serverStreams = [];
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession, &$serverStreams): void {
            $serverSession = $server->acceptWebTransport($request);
            $serverSession->onStream(static function (WebTransportStream $stream) use (&$serverStreams): void {
                $serverStreams[$stream->id()] = $stream;
            });
        });
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $clientSession = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        $stream = $clientSession->openBidirectionalStream();
        $stream->write('part');
        $stream->reset(123);
        $this->pump($clientQuic, $serverQuic);
        $serverStream = $serverStreams[$stream->streamId] ?? null;
        self::assertInstanceOf(WebTransportStream::class, $serverStream);
        self::assertSame(123, $serverStream->resetErrorCode());
        self::assertSame(WebTransportCapsule::applicationToHttpCode(123), $serverQuic->resetErrorCode($stream->streamId));

        $stream2 = $clientSession->openBidirectionalStream();
        $stream2->write('x');
        $this->pump($clientQuic, $serverQuic);
        $server->handleStreamReset($stream2->streamId, 0x123, 1);
        $serverStream2 = $serverStreams[$stream2->streamId] ?? null;
        self::assertInstanceOf(WebTransportStream::class, $serverStream2);
        self::assertTrue($serverStream2->isReset());
        self::assertNull($serverStream2->resetErrorCode());

        [$clientQuic2, $serverQuic2] = $this->h3Pair();
        $server2 = new Http3Connection($serverQuic2, true);
        $client2 = new Http3Connection($clientQuic2, false);
        $pendingRequests = [];
        $accepted = [];
        $server2->onRequest(static function (Http3Request $request) use ($server2, &$pendingRequests, &$accepted): void {
            $pendingRequests[] = $request;

            if (\count($pendingRequests) === 2) {
                $accepted[] = $server2->acceptWebTransport($pendingRequests[1]);
                $accepted[] = $server2->acceptWebTransport($pendingRequests[0]);
            }
        });
        $this->pump($clientQuic2, $serverQuic2, $clientQuic2->start());
        $first = $client2->openWebTransportSession('localhost', '/first');
        $second = $client2->openWebTransportSession('localhost', '/second');
        $this->pump($clientQuic2, $serverQuic2);
        self::assertTrue($first->isEstablished());
        self::assertTrue($second->isEstablished());
        self::assertCount(2, $accepted);
    }

    #[Test]
    public function webTransportSessionErrorsStayIsolatedFromConnectionAndSiblingSessions(): void
    {
        [$clientQuic, $serverQuic] = $this->h3Pair();
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSessions = [];
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSessions): void {
            if ($request->path === '/wt-a') {
                $serverSessions['a'] = $server->acceptWebTransport($request);

                return;
            }

            if ($request->path === '/wt-b') {
                $session = $server->acceptWebTransport($request);
                $serverSessions['b'] = $session;
                $session->onStream(static function (WebTransportStream $stream): void {
                    $stream->onData(static function (string $data, bool $fin) use ($stream): void {
                        if ($stream->canWrite()) {
                            $stream->write('echo:' . $data, $fin);
                        }
                    });
                });

                return;
            }

            $server->respond($request->streamId, 200, [], 'ok:' . $request->path);
        });
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());

        $sessionA = $client->openWebTransportSession('localhost', '/wt-a');
        $sessionB = $client->openWebTransportSession('localhost', '/wt-b');
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($sessionA->isEstablished());
        self::assertTrue($sessionB->isEstablished());
        self::assertArrayHasKey('a', $serverSessions);
        self::assertArrayHasKey('b', $serverSessions);

        $response = null;
        $client->request(
            'GET',
            '/before',
            [],
            '',
            true,
            null,
            static function (Http3Response $received) use (&$response): void {
                $response = $received;
            },
            'example.test',
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertInstanceOf(Http3Response::class, $response);
        self::assertSame('ok:/before', $response->body);

        $server->sendWebTransportCapsule(
            $serverSessions['a']->sessionId,
            WebTransportCapsule::DRAIN_SESSION,
            'bad',
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($sessionA->isClosed());
        self::assertTrue($serverSessions['a']->isClosed());
        self::assertFalse($sessionB->isClosed());
        self::assertFalse($serverSessions['b']->isClosed());
        self::assertFalse($clientQuic->isClosed());
        self::assertFalse($serverQuic->isClosed());

        try {
            $sessionA->receiveCapsuleData('x');
            self::fail('Closed session must reject additional capsule data');
        } catch (Http3Exception $exception) {
            self::assertSame(Http3ErrorCode::H3_MESSAGE_ERROR, $exception->errorCode());
            self::assertSame($sessionA->sessionId, $exception->streamId());
        }

        $stream = $sessionB->openBidirectionalStream();
        $echo = null;
        $stream->onData(static function (string $data, bool $fin) use (&$echo): void {
            $echo = [$data, $fin];
        });
        $stream->write('alive', true);
        $this->pump($clientQuic, $serverQuic);
        self::assertSame(['echo:alive', true], $echo);

        $server->sendWebTransportCapsule(
            $serverSessions['b']->sessionId,
            WebTransportCapsule::MAX_DATA,
            VarInt::encode(1),
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($sessionB->isClosed());
        self::assertTrue($serverSessions['b']->isClosed());
        self::assertFalse($clientQuic->isClosed());
        self::assertFalse($serverQuic->isClosed());

        try {
            $client->sendWebTransportDatagram(1000, 'unknown');
            self::fail('Datagram for unknown WebTransport session must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $after = null;
        $client->request(
            'GET',
            '/after',
            [],
            '',
            true,
            null,
            static function (Http3Response $received) use (&$after): void {
                $after = $received;
            },
            'example.test',
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertInstanceOf(Http3Response::class, $after);
        self::assertSame('ok:/after', $after->body);
        self::assertFalse($clientQuic->isClosed());
        self::assertFalse($serverQuic->isClosed());
    }

    #[Test]
    public function capsuleCodecNextAndIncompleteCapsuleOnEndStream(): void
    {
        $wire = CapsuleCodec::encode(new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(5)))
            . CapsuleCodec::encode(new Capsule(WebTransportCapsule::DATAGRAM, 'abc'));
        $offset = 0;
        $first = CapsuleCodec::tryReadFrame($wire, $offset);
        self::assertNotNull($first);
        self::assertSame(WebTransportCapsule::MAX_DATA, $first['value']);
        $firstLength = \strlen(CapsuleCodec::encode(new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(5))));
        self::assertSame($firstLength, $first['next']);
        $offset = $first['next'];
        $second = CapsuleCodec::tryReadFrame($wire, $offset);
        self::assertNotNull($second);
        self::assertSame(WebTransportCapsule::DATAGRAM, $second['value']);
        self::assertSame(\strlen($wire), $second['next']);

        $decoder = new CapsuleDecoder();
        $partial = CapsuleCodec::encode(new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(100)));
        self::assertSame([], $decoder->push(\substr($partial, 0, -2)));
        self::assertGreaterThan(0, $decoder->bufferedBytes());

        [$clientQuic, $serverQuic] = $this->h3Pair();
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession): void {
            $serverSession = $server->acceptWebTransport($request);
        });
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $clientSession = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        self::assertInstanceOf(WebTransportSession::class, $serverSession);
        $serverQuic->writeStream(
            $serverSession->sessionId,
            Http3FrameCodec::encodeFrame(Http3FrameType::DATA, \substr($partial, 0, -2)),
            true,
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientSession->isClosed());
        self::assertTrue($serverSession->isClosed());
    }

    #[Test]
    public function http3ValidatesBooleanSettingsAndDraft17ClientNegotiation(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $rawClient = QuicConnection::client(insecure: true);
        $rawServer = QuicConnection::server($certificatePem, $privateKey);
        $h3 = new Http3Connection($rawServer, true);
        $this->pump($rawClient, $rawServer, $rawClient->start());
        $control = $rawClient->openUnidirectionalStream();
        $rawClient->writeStream(
            $control,
            VarInt::encode(0x00) . Http3FrameCodec::encodeFrame(
                Http3FrameType::SETTINGS,
                Http3Settings::encode([Http3Setting::H3_DATAGRAM => 2]),
            ),
            false,
        );
        $this->pump($rawClient, $rawServer);
        self::assertTrue($rawServer->isClosed());
        self::assertSame(Http3ErrorCode::H3_SETTINGS_ERROR, $rawServer->closeErrorCode());

        [$clientQuic, $serverQuic] = $this->h3Pair();
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false, [
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_INITIAL_MAX_DATA => 1_048_576,
            Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 10,
            Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 10,
        ]);
        $serverSession = null;
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession): void {
            $serverSession = $server->acceptWebTransport($request);
        });
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        self::assertTrue($server->supportsWebTransport());
        self::assertTrue($client->supportsWebTransport());
        $session = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($session->isEstablished());
        self::assertInstanceOf(WebTransportSession::class, $serverSession);
    }

    #[Test]
    public function http3PriorityUpdateReprioritizesAndRejectsInvalidPlacement(): void
    {
        [$clientQuic, $serverQuic] = $this->h3Pair();
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $server->onRequest(static function (Http3Request $request): void {
        });
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $streamId = $client->request('GET', '/priority', [], '', true, null, null, 'example.test');
        $this->pump($clientQuic, $serverQuic);
        $client->setStreamPriority($streamId, 1, true);
        $this->pump($clientQuic, $serverQuic);
        self::assertSame(['urgency' => 1, 'incremental' => true], $server->streamPriority($streamId));
        self::assertSame(['urgency' => 1, 'incremental' => true], $serverQuic->streamPriority($streamId));

        $clientQuic->writeStream(
            2,
            Http3FrameCodec::encodeFrame(
                Http3FrameType::PRIORITY_UPDATE_REQUEST,
                VarInt::encode(1) . 'u=0',
            ),
            false,
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($serverQuic->isClosed());
        self::assertSame(Http3ErrorCode::H3_ID_ERROR, $serverQuic->closeErrorCode());
    }

    #[Test]
    public function http3PushStreamRequiresHeadersBeforeData(): void
    {
        [$clientQuic, $serverQuic] = $this->h3Pair();
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $server->onRequest(static function (Http3Request $request): void {
        });
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $streamId = $client->request('GET', '/push', [], '', true, null, null, 'example.test');
        $this->pump($clientQuic, $serverQuic);

        $promise = Http3FrameCodec::encodeFrame(
            Http3FrameType::PUSH_PROMISE,
            VarInt::encode(0) . QPack::encodeLiteralSection([
                [':method', 'GET'],
                [':scheme', 'https'],
                [':authority', 'example.test'],
                [':path', '/asset'],
            ]),
        );
        $serverQuic->writeStream($streamId, $promise, false);
        $pushStream = $server->openUnidirectionalStream();
        $serverQuic->writeStream(
            $pushStream,
            VarInt::encode(0x01) . VarInt::encode(0)
                . Http3FrameCodec::encodeFrame(Http3FrameType::DATA, 'early'),
            true,
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientQuic->isClosed());
        self::assertSame(Http3ErrorCode::H3_FRAME_UNEXPECTED, $clientQuic->closeErrorCode());
    }

    #[Test]
    public function http3RejectsPushPromiseAfterRequestFinished(): void
    {
        [$clientQuic, $serverQuic] = $this->h3Pair();
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $server->onRequest(static function (Http3Request $request) use ($server): void {
            $server->respond($request->streamId, 200, [], 'ok');
        });
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $client->request('GET', '/finished', [], '', true, null, null, 'example.test');
        $this->pump($clientQuic, $serverQuic);

        try {
            $server->pushPromise(0, 'GET', '/late');
            self::fail('PUSH_PROMISE after request completion must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function http3QpackDecompressionFailureClosesConnectionAndParserIsBounded(): void
    {
        [$client, $server, $h3, $control] = $this->rawClientWithServer([
            Http3Setting::QPACK_MAX_TABLE_CAPACITY => 4096,
            Http3Setting::QPACK_BLOCKED_STREAMS => 0,
        ]);
        $encoder = new QPackEncoder(4096, false, 1);
        $block = $encoder->encode([['x-blocked', 'value']], 0);
        $streamId = $client->openBidirectionalStream();
        $client->writeStream(
            $streamId,
            Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, $block),
            true,
        );
        $this->pump($client, $server);
        self::assertTrue($server->isClosed());
        self::assertSame(Http3ErrorCode::QPACK_DECOMPRESSION_FAILED, $server->closeErrorCode());

        $parser = new Http3FrameParser(16);
        $frame = Http3FrameCodec::encodeFrame(Http3FrameType::DATA, \str_repeat('x', 17));

        try {
            $parser->push($frame);
            self::fail('Frame payload limit must be enforced');
        } catch (Http3Exception $exception) {
            self::assertSame(Http3ErrorCode::H3_EXCESSIVE_LOAD, $exception->errorCode());
        }
    }

    #[Test]
    public function http3OutgoingHeaderValidationAndPendingDatagramLimit(): void
    {
        [$clientQuic, $serverQuic] = $this->h3Pair();
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());

        foreach ([
            ['X-Bad' => '1'],
            ['x-bad' => "bad\r\nvalue"],
            ['connection' => 'close'],
            ['te' => 'gzip'],
            [':path' => '/extra'],
        ] as $headers) {
            try {
                $client->request('GET', '/', $headers, '', true, null, null, 'example.test');
                self::fail('Invalid outgoing HTTP/3 header must fail');
            } catch (Http3Exception) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $server->respond(0, 200, ['connection' => 'close']);
            self::fail('Invalid outgoing response header must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $session = $client->openWebTransportSession('localhost', '/wt');
        for ($index = 0; $index < 1100; $index++) {
            $session->deliverDatagram('d' . $index);
        }

        $received = [];
        $session->onDatagram(static function (string $payload) use (&$received): void {
            $received[] = $payload;
        });
        self::assertCount(1024, $received);
        self::assertSame('d0', $received[0]);
        self::assertSame('d1023', $received[1023]);
    }

    #[Test]
    public function http3PushStreamPendingBufferIsBounded(): void
    {
        $manager = new Http3PushManager();
        $headers = [
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'a'],
            [':path', '/asset'],
        ];
        $manager->applyPushPromise(0, 0, $headers);

        try {
            $manager->bufferPendingPushStream(4, 1, \str_repeat('x', 1_048_577), false);
            self::fail('Pending push stream buffer must be bounded');
        } catch (Http3Exception $exception) {
            self::assertSame(Http3ErrorCode::H3_EXCESSIVE_LOAD, $exception->errorCode());
        }
    }

    /**
     * @param array<int, int> $serverSettings
     * @return array{0: QuicConnection, 1: QuicConnection, 2: Http3Connection, 3: int}
     */
    private function rawClientWithServer(array $serverSettings = []): array
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $h3 = new Http3Connection($server, true, $serverSettings === [] ? null : $serverSettings);
        $this->pump($client, $server, $client->start());
        $control = $client->openUnidirectionalStream();
        $clientSettings = [
            Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_ENABLED => 1,
            Http3Setting::WT_INITIAL_MAX_DATA => 1_048_576,
            Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 100,
            Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 100,
        ];
        $client->writeStream(
            $control,
            VarInt::encode(0x00) . Http3FrameCodec::encodeFrame(
                Http3FrameType::SETTINGS,
                Http3Settings::encode($clientSettings),
            ),
            false,
        );
        $this->pump($client, $server);
        self::assertTrue($h3->isReady());

        return [$client, $server, $h3, $control];
    }

    /**
     * @return array{0: QuicConnection, 1: QuicConnection}
     */
    private function h3Pair(): array
    {
        [$privateKey, $certificatePem] = self::generateCertificate();

        return [
            QuicConnection::client(insecure: true),
            QuicConnection::server($certificatePem, $privateKey),
        ];
    }

    /**
     * @param list<string> $initial
     */
    private function pump(QuicConnection $client, QuicConnection $server, array $initial = []): void
    {
        $toServer = [...$initial, ...$client->flush()];
        $toClient = $server->flush();

        for ($round = 0; $round < 300; $round++) {
            $nextToServer = [];
            $nextToClient = [];

            foreach ($toServer as $datagram) {
                $nextToClient = [...$nextToClient, ...$server->receiveDatagram($datagram)];
            }

            foreach ($toClient as $datagram) {
                $nextToServer = [...$nextToServer, ...$client->receiveDatagram($datagram)];
            }

            $nextToServer = [...$nextToServer, ...$client->flush()];
            $nextToClient = [...$nextToClient, ...$server->flush()];

            if ($nextToServer === [] && $nextToClient === []) {
                return;
            }

            $toServer = $nextToServer;
            $toClient = $nextToClient;
        }

        self::fail('HTTP/3 datagram pump did not converge');
    }

    /**
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateCertificate(): array
    {
        $key = @\openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $csr = @\openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
