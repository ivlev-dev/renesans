<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;

final class QuicPrioritySchedulerTest extends TestCase
{
    #[Test]
    public function validatesAndStoresStreamPriorities(): void
    {
        $client = QuicConnection::client(insecure: true);

        self::assertSame(['urgency' => 3, 'incremental' => false], $client->streamPriority(0));
        $client->setStreamPriority(12, 0, true);
        self::assertSame(['urgency' => 0, 'incremental' => true], $client->streamPriority(12));
        $client->setStreamPriority(12);
        self::assertSame(['urgency' => 3, 'incremental' => false], $client->streamPriority(12));

        try {
            $client->setStreamPriority(-1, 0);
            self::fail('Negative stream ID must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        try {
            $client->setStreamPriority(0, 8);
            self::fail('Urgency above 7 must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        try {
            $client->streamPriority(-1);
            self::fail('Negative stream ID must be rejected by streamPriority()');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function schedulesQueuedStreamsByUrgencyAndIncrementalWhenCongestionWindowIsFull(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->connect($client, $server);

        $streams = [];
        $events = [];
        $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$events): void {
            $events[] = $id;
        });

        $low = $client->openBidirectionalStream();
        $high = $client->openBidirectionalStream();
        $incremental = $client->openBidirectionalStream();
        $streams[] = $low;

        $client->setStreamPriority($low, 7, false);
        $client->setStreamPriority($high, 0, false);
        $client->setStreamPriority($incremental, 0, true);

        $client->writeStream($low, \str_repeat('L', 30_000));
        self::assertGreaterThan(0, $client->pendingSendFrameCount());

        $client->writeStream($high, \str_repeat('H', 3_000));
        $client->writeStream($incremental, \str_repeat('I', 3_000));

        $expectedPrefix = [
            $high,
            $high,
            $high,
            $incremental,
            $incremental,
            $incremental,
        ];
        self::assertSame($expectedPrefix, \array_slice($client->pendingStreamOrder(), 0, 6));

        $initial = $client->flush();
        self::assertNotEmpty($initial);

        foreach ($initial as $datagram) {
            $server->receiveDatagram($datagram);
        }

        $acks = $server->onTimeout(\microtime(true) + 1.0);
        self::assertNotEmpty($acks);
        $released = [];

        foreach ($acks as $datagram) {
            $released = [...$released, ...$client->receiveDatagram($datagram)];
        }

        self::assertNotEmpty($released);

        foreach ($released as $datagram) {
            $server->receiveDatagram($datagram);
        }

        $scheduledEvents = \array_values(\array_filter(
            $events,
            static fn (int $id): bool => $id === $high || $id === $incremental,
        ));

        self::assertNotEmpty($scheduledEvents);
        self::assertSame($expectedPrefix, \array_slice($scheduledEvents, 0, 6));
    }

    #[Test]
    public function reordersQueuedStreamsWhenPriorityChangesBeforeFlush(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->connect($client, $server);

        $filler = $client->openBidirectionalStream();
        $streamA = $client->openBidirectionalStream();
        $streamB = $client->openBidirectionalStream();

        $client->setStreamPriority($filler, 7, false);
        $client->writeStream($filler, \str_repeat('F', 30_000));
        self::assertGreaterThan(0, $client->pendingSendFrameCount());

        $client->setStreamPriority($streamA, 4, false);
        $client->setStreamPriority($streamB, 4, false);
        $client->writeStream($streamA, \str_repeat('A', 2_000));
        $client->writeStream($streamB, \str_repeat('B', 2_000));
        self::assertSame(
            [$streamA, $streamA, $streamB, $streamB],
            \array_slice($client->pendingStreamOrder(), 0, 4),
        );

        $client->setStreamPriority($streamA, 6, false);
        self::assertSame(
            [$streamB, $streamB, $streamA, $streamA],
            \array_slice($client->pendingStreamOrder(), 0, 4),
        );

        $client->setStreamPriority($streamA, 0, false);
        $client->setStreamPriority($streamB, 0, true);
        self::assertSame(
            [$streamA, $streamA, $streamB, $streamB],
            \array_slice($client->pendingStreamOrder(), 0, 4),
        );
    }

    #[Test]
    public function interleavesIncrementalStreamsAndKeepsNonIncrementalFirst(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->connect($client, $server);

        $filler = $client->openBidirectionalStream();
        $client->setStreamPriority($filler, 7, false);
        $client->writeStream($filler, \str_repeat('F', 30_000));
        self::assertGreaterThan(0, $client->pendingSendFrameCount());

        $incA = $client->openBidirectionalStream();
        $incB = $client->openBidirectionalStream();
        $plain = $client->openBidirectionalStream();

        $client->setStreamPriority($incA, 0, true);
        $client->setStreamPriority($incB, 0, true);
        $client->setStreamPriority($plain, 0, false);

        $client->writeStream($incA, \str_repeat('a', 3_000));
        $client->writeStream($incB, \str_repeat('b', 3_000));
        $client->writeStream($plain, \str_repeat('p', 2_000));

        self::assertSame(
            [$plain, $plain, $incA, $incB, $incA, $incB, $incA, $incB],
            \array_slice($client->pendingStreamOrder(), 0, 8),
        );
    }

    #[Test]
    public function preservesFifoAndStreamOffsetOrderForEqualPriorities(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->connect($client, $server);

        $filler = $client->openBidirectionalStream();
        $streamT = $client->openBidirectionalStream();
        $streamU = $client->openBidirectionalStream();
        $serverChunks = [];
        $serverEvents = [];

        $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$serverChunks, &$serverEvents): void {
            $serverEvents[] = $id;

            if ($id === 4) {
                $serverChunks[] = $data;
            }
        });

        $client->setStreamPriority($filler, 7, false);
        $client->writeStream($filler, \str_repeat('F', 30_000));
        self::assertGreaterThan(0, $client->pendingSendFrameCount());

        $client->setStreamPriority($streamT, 0, false);
        $client->setStreamPriority($streamU, 0, false);

        $payload = '';

        for ($index = 0; $index < 10; $index++) {
            $payload .= \str_repeat(\chr((\ord('A') + $index) & 0xFF), 1_000);
        }

        $client->writeStream($streamT, $payload, true);
        $client->writeStream($streamU, 'u-data', true);

        self::assertSame(
            [...\array_fill(0, 10, $streamT), $streamU],
            \array_slice($client->pendingStreamOrder(), 0, 11),
        );

        $initial = $client->flush();
        self::assertNotEmpty($initial);

        foreach ($initial as $datagram) {
            $server->receiveDatagram($datagram);
        }

        $acks = $server->onTimeout(\microtime(true) + 1.0);
        $released = [];

        foreach ($acks as $datagram) {
            $released = [...$released, ...$client->receiveDatagram($datagram)];
        }

        foreach ($released as $datagram) {
            $server->receiveDatagram($datagram);
        }

        $scheduledEvents = \array_values(\array_filter(
            $serverEvents,
            static fn (int $id): bool => $id === $streamT || $id === $streamU,
        ));

        self::assertSame(
            [...\array_fill(0, 10, $streamT), $streamU],
            \array_slice($scheduledEvents, 0, 11),
        );
        self::assertSame($payload, $server->receivedStreamData($streamT));
        self::assertTrue($server->isStreamFinished($streamT));

        $letters = '';

        foreach ($serverChunks as $chunk) {
            $letters .= $chunk[0];
        }

        self::assertSame('ABCDEFGHIJ', $letters);
    }

    #[Test]
    public function sendsQueuedControlFramesBeforeStreamData(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->connect($client, $server);

        $events = [];
        $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$events): void {
            $events[] = 'data:' . $id;
        });
        $server->onStopSending(static function (int $id, int $errorCode) use (&$events): void {
            $events[] = 'stop:' . $id . ':' . $errorCode;
        });

        $filler = $client->openBidirectionalStream();
        $client->setStreamPriority($filler, 7, false);
        $client->writeStream($filler, \str_repeat('F', 30_000));
        self::assertGreaterThan(0, $client->pendingSendFrameCount());

        $initial = $client->flush();
        self::assertNotEmpty($initial);

        foreach ($initial as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertGreaterThan(0, $client->pendingSendFrameCount());
        $client->stopSending($filler, 42);

        $events = [];
        $afterStop = $client->flush();

        foreach ($afterStop as $datagram) {
            $server->receiveDatagram($datagram);
        }

        $acks = $server->onTimeout(\microtime(true) + 1.0);
        $released = [];

        foreach ($acks as $datagram) {
            $released = [...$released, ...$client->receiveDatagram($datagram)];
        }

        self::assertNotEmpty($released);

        foreach ($released as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertNotEmpty($events);
        self::assertSame('stop:' . $filler . ':42', $events[0]);
        self::assertContains('data:' . $filler, $events);
    }

    #[Test]
    public function retransmitsLostStreamFrameThroughPriorityQueue(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->connect($client, $server);

        $events = [];
        $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$events): void {
            $events[] = $id;
        });

        $low = $client->openBidirectionalStream();
        $high = $client->openBidirectionalStream();
        $client->setStreamPriority($low, 7, false);
        $client->setStreamPriority($high, 0, false);

        $client->writeStream($low, \str_repeat('L', 15_000));
        self::assertGreaterThan(0, $client->pendingSendFrameCount());
        $initial = $client->flush();
        self::assertNotEmpty($initial);

        // Drop the first STREAM packet carrying offset 0 and deliver the rest.
        foreach (\array_slice($initial, 1) as $datagram) {
            $server->receiveDatagram($datagram);
        }

        $client->writeStream($high, 'high-priority', true);

        $acks = $server->onTimeout(\microtime(true) + 1.0);
        self::assertNotEmpty($acks);

        $events = [];
        $released = [];

        foreach ($acks as $datagram) {
            $released = [...$released, ...$client->receiveDatagram($datagram)];
        }

        self::assertNotEmpty($released);

        foreach ($released as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertNotEmpty($events);
        self::assertSame($high, $events[0]);
        self::assertContains($low, $events);
    }

    private function connect(QuicConnection $client, QuicConnection $server): void
    {
        $toServer = [...$client->start(), ...$client->flush()];

        for ($round = 0; $round < 100; $round++) {
            $toClient = [];

            foreach ($toServer as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }

            $toServer = [];

            foreach ($toClient as $datagram) {
                $toServer = [...$toServer, ...$client->receiveDatagram($datagram)];
            }

            $toServer = [...$toServer, ...$client->flush()];

            if ($toServer === []) {
                return;
            }
        }

        self::fail('Handshake did not converge');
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
        $certificate = @\openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
