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
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3FrameCodec;
use Renesans\Quic\Http3\Http3FrameType;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Renesans\Quic\WebTransport\WebTransportSession;

final class WebTransportCapsuleSemanticsTest extends TestCase
{
    #[Test]
    public function decodesCoalescedPartialAndUnknownCapsulesWithoutLosingBuffer(): void
    {
        $first = new Capsule(0x123456, 'unknown-value');
        $second = new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(64));
        $third = new Capsule(0x00, '');
        $wire = CapsuleCodec::encode($first) . CapsuleCodec::encode($second) . CapsuleCodec::encode($third);

        $decoder = new CapsuleDecoder();
        $decoded = [];

        foreach (\str_split($wire, 1) as $byte) {
            foreach ($decoder->push($byte) as $capsule) {
                $decoded[] = $capsule;
            }
        }

        self::assertSame(0, $decoder->bufferedBytes());
        self::assertCount(3, $decoded);
        self::assertSame(0x123456, $decoded[0]->type);
        self::assertSame('unknown-value', $decoded[0]->value);
        self::assertSame(WebTransportCapsule::MAX_DATA, $decoded[1]->type);
        self::assertSame(VarInt::encode(64), $decoded[1]->value);
        self::assertSame(0, $decoded[2]->type);
        self::assertSame('', $decoded[2]->value);

        // Coalesced in a single chunk.
        $decoded = $decoder->push($wire);
        self::assertCount(3, $decoded);
        self::assertSame(0, $decoder->bufferedBytes());

        // Truncated header/value leaves offset untouched.
        $offset = 0;
        $truncated = \substr(CapsuleCodec::encode($second), 0, -1);
        self::assertNull(CapsuleCodec::decodeFrom($truncated, $offset));
        self::assertSame(0, $offset);
        self::assertCount(0, $decoder->push($truncated));
        self::assertGreaterThan(0, $decoder->bufferedBytes());
    }

    #[Test]
    public function enforcesCapsuleSizeLimitsAgainstOversizedLengths(): void
    {
        $oversized = VarInt::encode(WebTransportCapsule::MAX_DATA)
            . VarInt::encode(CapsuleCodec::MAX_CAPSULE_SIZE + 1);
        $offset = 0;

        try {
            CapsuleCodec::decodeFrom($oversized, $offset);
            self::fail('Oversized capsule length must be rejected');
        } catch (Http3Exception) {
            self::assertSame(0, $offset);
        }

        try {
            CapsuleCodec::decodeOne($oversized, 16);
            self::fail('Capsule exceeding explicit limit must be rejected');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $decoder = new CapsuleDecoder(16);

        try {
            $decoder->push($oversized);
            self::fail('Decoder must reject capsule larger than its limit');
        } catch (Http3Exception) {
            self::assertSame(0, $decoder->bufferedBytes());
        }

        try {
            new CapsuleDecoder(-1);
            self::fail('Negative capsule limit must be rejected');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function ignoresUnknownAndRejectsMalformedCapsulesOnSession(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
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

        $closed = 0;
        $clientSession->onClosed(static function () use (&$closed): void {
            $closed++;
        });

        $unknown = CapsuleCodec::encode(new Capsule(0x9999, 'ignored'))
            . CapsuleCodec::encode(new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(4096)));
        $clientSession->receiveCapsuleData($unknown);
        self::assertFalse($clientSession->isClosed());
        self::assertSame(0, $closed);

        try {
            $clientSession->receiveCapsuleData(
                CapsuleCodec::encode(new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(1) . 'x')),
            );
            self::fail('Trailing bytes in capsule must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $clientSession->receiveCapsuleData(
                CapsuleCodec::encode(new Capsule(WebTransportCapsule::CLOSE_SESSION, 'ab')),
            );
            self::fail('Truncated close payload must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $clientSession->close(-1, 'bad');
            self::fail('Negative close error code must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $clientSession->drain(0x1_0000_0000, 'bad');
            self::fail('Out-of-range drain error code must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        // Malformed/oversized capsule arriving on the QUIC session stream is rejected.
        $oversizedFrame = Http3FrameCodec::encodeFrame(
            Http3FrameType::DATA,
            VarInt::encode(WebTransportCapsule::MAX_DATA)
                . VarInt::encode(CapsuleCodec::MAX_CAPSULE_SIZE + 10),
        );
        $server->writeStream($serverSession->sessionId, $oversizedFrame, false);

        $rejected = false;
        $toClient = $serverQuic->flush();

        try {
            $toServer = [...$clientQuic->flush()];
            $rounds = 0;

            while (($toServer !== [] || $toClient !== []) && $rounds++ < 100) {
                $nextToClient = [];

                foreach ($toServer as $datagram) {
                    $nextToClient = [...$nextToClient, ...$serverQuic->receiveDatagram($datagram)];
                }

                $nextToServer = [];

                foreach ($toClient as $datagram) {
                    $nextToServer = [...$nextToServer, ...$clientQuic->receiveDatagram($datagram)];
                }

                $toServer = [...$nextToServer, ...$clientQuic->flush()];
                $toClient = [...$nextToClient, ...$serverQuic->flush()];
            }
        } catch (Http3Exception) {
            $rejected = true;
        }

        self::assertTrue($rejected);
        self::assertFalse($clientSession->isClosed());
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
