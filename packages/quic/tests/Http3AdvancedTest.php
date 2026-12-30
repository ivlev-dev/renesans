<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\Http3\Http3Response;
use Renesans\Quic\Http3\Http3Setting;
use Renesans\Quic\Http3\QPack;
use Renesans\Quic\Http3\QPackBlockedException;
use Renesans\Quic\Http3\QPackDecoder;
use Renesans\Quic\Http3\QPackDynamicTable;
use Renesans\Quic\Http3\QPackEncoder;
use Renesans\Quic\Http3\QPackHuffman;
use Renesans\Quic\QuicConnection;

final class Http3AdvancedTest extends TestCase
{
    #[Test]
    public function huffmanCodesRfc7541ExamplesAndDecodesHuffmanQpackStrings(): void
    {
        $www = QPackHuffman::encode('www.example.com');
        self::assertSame('f1e3c2e5f23a6ba0ab90f4ff', \bin2hex($www));
        self::assertSame('www.example.com', QPackHuffman::decode($www));

        $noCache = QPackHuffman::encode('no-cache');
        self::assertSame('a8eb10649cbf', \bin2hex($noCache));
        self::assertSame('no-cache', QPackHuffman::decode($noCache));

        $headers = [
            ['x-custom', 'www.example.com'],
            ['cookie', 'session=' . \str_repeat('abc', 10)],
            ['x-empty', ''],
        ];
        self::assertSame($headers, QPack::decode(QPack::encode($headers, null, true)));
        self::assertSame($headers, QPack::decode(QPack::encode($headers, null, false)));

        $block = "\x00\x00"
            . QPack::encodeString('x-custom', 3, 0x20, false, 0x08)
            . QPack::encodeInt(\strlen($www), 7, 0x80)
            . $www;
        self::assertSame([['x-custom', 'www.example.com']], QPack::decode($block));

        try {
            QPackHuffman::decode("\xff");
            self::fail('Invalid Huffman padding must be rejected');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function dynamicTableEvictsEntriesAndHonoursCapacityChanges(): void
    {
        $empty = new QPackDynamicTable(0);

        try {
            $empty->insert('a', '1');
            self::fail('Entry cannot fit into zero-capacity table');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $table = new QPackDynamicTable(100);
        self::assertSame(0, $table->insert('a', '1'));
        self::assertSame(1, $table->insert('b', '2'));
        self::assertSame(2, $table->count());
        self::assertSame(68, $table->size());
        self::assertSame(2, $table->insert('c', '3'));
        self::assertSame(3, $table->insertCount());
        self::assertSame(1, $table->droppedCount());
        self::assertSame(2, $table->count());
        self::assertFalse($table->has(0));
        self::assertSame(2, $table->findExact('c', '3'));
        self::assertSame(1, $table->findName('b'));
        self::assertSame([['b', '2'], ['c', '3']], $table->entries());

        try {
            $table->get(0);
            self::fail('Evicted entry must not be readable');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $table->setCapacity(34);
        self::assertSame(1, $table->count());
        self::assertSame(['c', '3'], $table->get(2));
        $table->setCapacity(0);
        self::assertSame(0, $table->count());
        self::assertSame(0, $table->size());
    }

    #[Test]
    public function encoderDecoderHandleBlockedStreamsDynamicReferencesAndEviction(): void
    {
        $encoder = new QPackEncoder(4096, true, 1);
        $decoder = new QPackDecoder(4096, 1);
        $headersA = [
            ['x-custom', 'www.example.com'],
            ['x-repeat', 'value-12345'],
        ];

        $blockA = $encoder->encode($headersA, 4);
        self::assertTrue($encoder->isStreamBlocked(4));
        self::assertSame(1, $encoder->blockedStreamCount());
        $instructionsA = $encoder->takeEncoderInstructions();
        self::assertNotSame('', $instructionsA);

        try {
            $decoder->decode($blockA, 4);
            self::fail('Decoder must block until encoder stream inserts arrive');
        } catch (QPackBlockedException $exception) {
            self::assertSame(4, $exception->streamId);
            self::assertSame(1, $exception->requiredInsertCount);
        }

        self::assertSame([4 => 1], $decoder->blockedStreams());

        // While one stream is blocked, maxBlockedStreams=1 forces the next stream to be non-blocking.
        $blockB = $encoder->encode([['x-other', 'second']], 8);
        self::assertSame(1, $encoder->blockedStreamCount());
        self::assertSame([['x-other', 'second']], $decoder->decode($blockB, 8));

        $instructionsB = $encoder->takeEncoderInstructions();
        self::assertNotSame('', $instructionsB);
        $decoder->feedEncoderStream($instructionsA . $instructionsB);
        $feedback = $decoder->takeDecoderInstructions();
        self::assertNotSame('', $feedback);
        $encoder->feedDecoderStream($feedback);

        $decodedA = $decoder->resumeStream(4);
        self::assertSame($headersA, $decodedA);
        $ack = $decoder->takeDecoderInstructions();
        $encoder->feedDecoderStream($ack);
        self::assertSame(0, $encoder->blockedStreamCount());

        // Second encode of the same headers uses dynamic references without new encoder instructions.
        $blockA2 = $encoder->encode($headersA, 12);
        self::assertSame('', $encoder->takeEncoderInstructions());
        self::assertSame($headersA, $decoder->decode($blockA2, 12));
        $encoder->feedDecoderStream($decoder->takeDecoderInstructions());

        // Eviction on both encoder and decoder with a small dynamic table.
        $smallEncoder = new QPackEncoder(100, false, 0);
        $smallDecoder = new QPackDecoder(100);

        foreach ([['a0', 'v0'], ['a1', 'v1'], ['a2', 'v2']] as $index => [$name, $value]) {
            $block = $smallEncoder->encode([[$name, $value]], 20 + $index * 4);
            $smallDecoder->feedEncoderStream($smallEncoder->takeEncoderInstructions());
            $smallEncoder->feedDecoderStream($smallDecoder->takeDecoderInstructions());
            self::assertSame([[$name, $value]], $smallDecoder->decode($block, 20 + $index * 4));
        }

        self::assertSame(1, $smallEncoder->table()->droppedCount());
        self::assertSame(1, $smallDecoder->table()->droppedCount());
        self::assertFalse($smallEncoder->table()->has(0));
        self::assertFalse($smallDecoder->table()->has(0));

        // Re-inserting an evicted header must still round-trip.
        $reinserted = $smallEncoder->encode([['a0', 'v0']], 40);
        $smallDecoder->feedEncoderStream($smallEncoder->takeEncoderInstructions());
        self::assertSame([['a0', 'v0']], $smallDecoder->decode($reinserted, 40));

        $smallEncoder->setTableCapacity(0);
        $smallDecoder->feedEncoderStream($smallEncoder->takeEncoderInstructions());
        self::assertSame(0, $smallEncoder->table()->count());
        self::assertSame(0, $smallDecoder->table()->count());
    }

    #[Test]
    public function qpackStreamCancellationClearsBlockedSectionAndNotifiesPeerEncoder(): void
    {
        $encoder = new QPackEncoder(4096, false, 4);
        $decoder = new QPackDecoder(4096, 4);
        $block = $encoder->encode([['x-dynamic', 'value']], 8);

        self::assertNull($decoder->tryDecode($block, 8));
        self::assertTrue($decoder->isBlocked(8));

        $decoder->cancelStream(8);
        self::assertFalse($decoder->isBlocked(8));
        self::assertTrue($decoder->hasPendingDecoderInstructions());
        $instruction = $decoder->takeDecoderInstructions();
        self::assertNotSame('', $instruction);
        $encoder->feedDecoderStream($instruction);
        self::assertFalse($encoder->isStreamBlocked(8));
    }

    #[Test]
    public function http3NegotiatesDynamicQpackAndRetriesBlockedHeaders(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $settings = [
            Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_ENABLED => 1,
            Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 10,
            Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 10,
            Http3Setting::WT_INITIAL_MAX_DATA => 1_048_576,
            Http3Setting::QPACK_MAX_TABLE_CAPACITY => 4096,
            Http3Setting::QPACK_BLOCKED_STREAMS => 4,
        ];
        $server = new Http3Connection($serverQuic, true, $settings);
        $client = new Http3Connection($clientQuic, false, $settings);
        $seenRequests = [];
        $server->onRequest(static function (Http3Request $request) use ($server, &$seenRequests): void {
            $seenRequests[] = $request;
            $server->respond(
                $request->streamId,
                200,
                ['x-echo' => 'pong', 'content-type' => 'text/plain'],
                'ok-' . $request->path,
            );
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        self::assertTrue($client->isReady());
        self::assertTrue($server->isReady());
        self::assertSame(4096, $client->peerSettings()[Http3Setting::QPACK_MAX_TABLE_CAPACITY]);
        self::assertSame(4, $client->peerSettings()[Http3Setting::QPACK_BLOCKED_STREAMS]);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $response = null;
            $client->request(
                'GET',
                '/dynamic-' . $attempt,
                ['x-custom' => 'www.example.com', 'x-attempt' => 'value-' . $attempt],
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
            self::assertSame(200, $response->status);
            self::assertSame('pong', $response->header('x-echo'));
            self::assertSame('ok-/dynamic-' . $attempt, $response->body);
            self::assertTrue($response->finished);
        }

        self::assertCount(3, $seenRequests);
        self::assertSame('/dynamic-2', $seenRequests[2]->path);
    }

    #[Test]
    public function goAwayGracefullyStopsNewRequestsAndNotifiesPeer(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $server->onRequest(static function (Http3Request $request) use ($server): void {
            $server->respond($request->streamId, 200, [], 'ok');
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $firstStream = $client->request('GET', '/first', [], '', true, null, null, 'example.test');
        $this->pump($clientQuic, $serverQuic);

        $goAwayEvents = [];
        $client->onGoAway(static function (int $id, int $errorCode) use (&$goAwayEvents): void {
            $goAwayEvents[] = [$id, $errorCode];
        });

        $server->goAway($firstStream, 0);
        self::assertTrue($server->isGoingAway());
        self::assertSame($firstStream, $server->localGoAwayStreamId());
        self::assertSame(0, $server->localGoAwayErrorCode());
        $this->pump($clientQuic, $serverQuic);

        self::assertTrue($client->isGoingAway());
        self::assertSame($firstStream, $client->peerGoAwayStreamId());
        self::assertSame(0, $client->peerGoAwayErrorCode());
        self::assertSame([[$firstStream, 0]], $goAwayEvents);

        try {
            $client->request('GET', '/after-goaway', [], '', true, null, null, 'example.test');
            self::fail('Client must reject new requests after GOAWAY');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $server->request('GET', '/local-goaway', [], '', true, null, null, 'example.test');
            self::fail('Server must reject new requests after sending GOAWAY');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function cancelsRequestAndResponseStreamsAndHandlesStopSending(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $seenRequest = null;
        $server->onRequest(static function (Http3Request $request) use ($server, &$seenRequest): void {
            $seenRequest = $request;
            $server->respond($request->streamId, 200, ['x-stream' => 'open'], '', false);
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());

        $response = null;
        $streamId = $client->request(
            'GET',
            '/cancel-me',
            [],
            '',
            false,
            null,
            static function (Http3Response $received) use (&$response): void {
                $response = $received;
            },
            'example.test',
        );
        $this->pump($clientQuic, $serverQuic);

        self::assertInstanceOf(Http3Request::class, $seenRequest);
        self::assertInstanceOf(Http3Response::class, $response);
        self::assertSame(200, $response->status);

        $serverCancels = [];
        $clientCancels = [];
        $server->onCancel(static function (int $id, int $errorCode) use (&$serverCancels): void {
            $serverCancels[] = [$id, $errorCode];
        });
        $client->onCancel(static function (int $id, int $errorCode) use (&$clientCancels): void {
            $clientCancels[] = [$id, $errorCode];
        });

        $server->cancelStream($streamId, 11);
        self::assertTrue($server->isStreamCancelled($streamId));
        self::assertSame(11, $server->cancelledErrorCode($streamId));
        self::assertSame([[$streamId, 11]], $serverCancels);
        self::assertTrue($seenRequest->cancelled);
        self::assertSame(11, $seenRequest->cancelErrorCode);

        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientQuic->isStreamReset($streamId));
        self::assertTrue($client->isStreamCancelled($streamId));
        self::assertSame(11, $client->cancelledErrorCode($streamId));
        $client->pollStreamCancellations();
        self::assertCount(1, $clientCancels);
        self::assertSame([$streamId, 11], $clientCancels[0]);
        self::assertTrue($response->cancelled);

        $secondStream = $client->request('GET', '/stop-sending', [], '', false, null, null, 'example.test');
        $this->pump($clientQuic, $serverQuic);
        $client->stopStream($secondStream, 8);
        self::assertTrue($client->isStreamStopped($secondStream));
        self::assertTrue($client->isStreamCancelled($secondStream));
        self::assertSame(8, $client->cancelledErrorCode($secondStream));
        self::assertContains([$secondStream, 8], $clientCancels);
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($server->isStreamStopped($secondStream));
        self::assertTrue($server->isStreamCancelled($secondStream));
        self::assertSame(8, $server->cancelledErrorCode($secondStream));
    }

    /**
     * @param list<string> $initial
     */
    private function pump(QuicConnection $client, QuicConnection $server, array $initial = []): void
    {
        $toServer = [...$initial, ...$client->flush()];
        $toClient = $server->flush();

        for ($round = 0; $round < 200; $round++) {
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
