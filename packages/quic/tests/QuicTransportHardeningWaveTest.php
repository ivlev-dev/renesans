<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Congestion\CongestionController;
use Renesans\Quic\Congestion\Pacer;
use Renesans\Quic\Crypto\InitialSecrets;
use Renesans\Quic\Crypto\PacketCipher;
use Renesans\Quic\Crypto\PacketKeys;
use Renesans\Quic\Crypto\StatelessReset;
use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\Frame\ConnectionCloseFrame;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\HandshakeDoneFrame;
use Renesans\Quic\Frame\MaxDataFrame;
use Renesans\Quic\Frame\MaxStreamDataFrame;
use Renesans\Quic\Frame\NewConnectionIdFrame;
use Renesans\Quic\Frame\NewTokenFrame;
use Renesans\Quic\Frame\PaddingFrame;
use Renesans\Quic\Frame\PathChallengeFrame;
use Renesans\Quic\Frame\PathResponseFrame;
use Renesans\Quic\Frame\PingFrame;
use Renesans\Quic\Frame\ResetStreamAtFrame;
use Renesans\Quic\Frame\ResetStreamFrame;
use Renesans\Quic\Frame\RetireConnectionIdFrame;
use Renesans\Quic\Frame\StopSendingFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\Internal\ConnectionAckState;
use Renesans\Quic\Internal\ConnectionCryptoState;
use Renesans\Quic\Internal\ConnectionFramePolicy;
use Renesans\Quic\Internal\ConnectionLossRecovery;
use Renesans\Quic\Internal\ConnectionPathState;
use Renesans\Quic\Internal\ConnectionStreamState;
use Renesans\Quic\Packet\HandshakePacket;
use Renesans\Quic\Packet\LongPacketType;
use Renesans\Quic\Packet\RetryPacket;
use Renesans\Quic\Packet\ShortPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicClient;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\QuicServer;
use Renesans\Quic\Tls\CertificateEntry;
use Renesans\Quic\Tls\CertificateMessage;
use Renesans\Quic\Tls\CertificateRequest;
use Renesans\Quic\Tls\CertificateValidator;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\ClientHello;
use Renesans\Quic\Tls\ClientResumptionTicket;
use Renesans\Quic\Tls\EarlyDataReplayCache;
use Renesans\Quic\Tls\ExtensionCodec;
use Renesans\Quic\Tls\ExtensionType;
use Renesans\Quic\Tls\HandshakeMessage;
use Renesans\Quic\Tls\HandshakeType;
use Renesans\Quic\Tls\InMemoryEarlyDataReplayCache;
use Renesans\Quic\Tls\Internal\CertificateData;
use Renesans\Quic\Tls\Internal\OcspResponse;
use Renesans\Quic\Tls\NewSessionTicket;
use Renesans\Quic\Tls\PreSharedKey;
use Renesans\Quic\Tls\ServerHello;
use Renesans\Quic\Tls\ServerTicketStore;
use Renesans\Quic\Tls\SessionTicketStorage;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Tls\Tls13Extensions;
use Renesans\Quic\Tls\Tls13Server;
use Renesans\Quic\Tls\TlsExtension;
use Renesans\Quic\Tls\X25519;
use Renesans\Quic\Tls\X509;
use Renesans\Quic\Transport\TransportParameters;
use Renesans\Quic\VarInt;
use Renesans\Server\UdpDatagram;
use Renesans\Server\UdpSocket;
use Time\Duration;

final class QuicTransportHardeningWaveTest extends TestCase
{
    private ?EventLoop $loop = null;

    protected function setUp(): void
    {
    }

    protected function tearDown(): void
    {
        if ($this->loop !== null) {
            Loop::reset();
            $this->loop = null;
        }
    }

    #[Test]
    public function activeConnectionProtocolErrorsSendConnectionCloseAndClose(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $parameters = new TransportParameters(
            initialMaxData: 10,
            initialMaxStreamDataBidiLocal: 10,
            initialMaxStreamDataBidiRemote: 10,
            initialMaxStreamDataUni: 10,
            initialMaxStreamsBidi: 10,
            initialMaxStreamsUni: 10,
        );
        $client = QuicConnection::client($parameters, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, $parameters, requireRetry: false);
        $this->exchangeQuic($client, $server, $client->start());

        $payload = FrameCodec::encode(new StreamFrame(0, 0, \str_repeat('a', 20), false))
            . FrameCodec::encode(new PaddingFrame(32));
        $packet = new ShortPacket($server->localConnectionId(), 10, $payload, 4);
        $keys = self::clientApplicationSecrets($client)->clientKeys;
        $outgoing = $server->receiveDatagram(PacketCipher::protect($packet, $keys));

        self::assertTrue($server->isClosed());
        self::assertSame(0x03, $server->closeErrorCode());
        self::assertNotEmpty($outgoing);
        $frames = $this->decodeDatagrams($outgoing, self::serverApplicationSecrets($server)->serverKeys, $server->localConnectionId()->length());
        $close = \array_values(\array_filter($frames, static fn (Frame $frame): bool => $frame instanceof ConnectionCloseFrame));
        self::assertCount(1, $close);
        self::assertSame(0x03, $close[0]->errorCode);
    }

    #[Test]
    public function serverInitialDatagramsArePaddedTo1200Bytes(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);
        $outgoing = [];

        foreach ($client->start() as $datagram) {
            $outgoing = [...$outgoing, ...$server->receiveDatagram($datagram)];
        }

        $sawInitial = false;

        foreach ($outgoing as $datagram) {
            $first = \ord($datagram[0]);

            if (($first & 0x80) !== 0 && LongPacketType::fromHeaderByte($first) === LongPacketType::Initial) {
                $sawInitial = true;
                self::assertGreaterThanOrEqual(1200, \strlen($datagram));
            }
        }

        self::assertTrue($sawInitial);
    }

    #[Test]
    public function certificateHostnameUsesDerSanNotOpenSslText(): void
    {
        [$caKey, $caPem] = self::generateSelfSigned(
            ['commonName' => 'Raw SAN CA'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        $caData = CertificateData::fromPem($caPem);
        $pem = self::createRawCertificateWithUriSan(
            $caData,
            $caKey,
            'target.example',
            'https://evil.example/a,DNS:target.example',
        );
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($pem))]);
        $parsed = \openssl_x509_parse($pem);
        $textSan = \is_array($parsed) ? ($parsed['extensions']['subjectAltName'] ?? '') : '';
        self::assertIsString($textSan);
        self::assertStringContainsString('DNS:target.example', $textSan);

        try {
            CertificateValidator::fromPem($caPem)->validate($message, 'target.example');
            self::fail('URI SAN containing a comma must not satisfy DNS hostname validation');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function nameConstraintsAreAppliedToIntermediateCertificates(): void
    {
        [$rootKey, $rootPem] = self::generateSelfSigned(
            ['commonName' => 'Constrained Root'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n"
            . "nameConstraints=critical,excluded;DNS:.bad.example\n",
        );
        [$intermediateKey, $intermediatePem] = self::generateSigned(
            $rootPem,
            $rootKey,
            ['commonName' => 'Bad Intermediate'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n"
            . 'subjectAltName=DNS:ca.bad.example',
            10,
        );
        [, $leafPem] = self::generateSigned(
            $intermediatePem,
            $intermediateKey,
            ['commonName' => 'ignored'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:api.example.test",
            2,
        );
        $message = new CertificateMessage([
            new CertificateEntry(X509::derFromPem($leafPem)),
            new CertificateEntry(X509::derFromPem($intermediatePem)),
        ]);

        try {
            CertificateValidator::fromPem($rootPem)->validate($message, 'api.example.test');
            self::fail('Name constraints must apply to intermediate certificate SANs');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function requireExplicitPolicyRejectsAnyPolicyAtLeaf(): void
    {
        [$rootKey, $rootPem] = self::generateSelfSigned(
            ['commonName' => 'Explicit Policy Root'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\npolicyConstraints=critical,requireExplicitPolicy:0",
        );
        [, $concretePem] = self::generateSigned(
            $rootPem,
            $rootKey,
            ['commonName' => 'ignored'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\n"
            . "subjectAltName=DNS:concrete.example.test\ncertificatePolicies=1.2.3.4",
            2,
        );
        [, $anyPem] = self::generateSigned(
            $rootPem,
            $rootKey,
            ['commonName' => 'ignored'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\n"
            . 'subjectAltName=DNS:any.example.test\ncertificatePolicies=2.5.29.32.0',
            3,
        );

        CertificateValidator::fromPem($rootPem)->validate(
            new CertificateMessage([new CertificateEntry(X509::derFromPem($concretePem))]),
            'concrete.example.test',
        );

        try {
            CertificateValidator::fromPem($rootPem)->validate(
                new CertificateMessage([new CertificateEntry(X509::derFromPem($anyPem))]),
                'any.example.test',
            );
            self::fail('requireExplicitPolicy=0 must reject anyPolicy-only leaf');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function strictRevocationFailsClosedWithUnrelatedStaticCrlAndWithoutEvidence(): void
    {
        $now = \time() + 5;
        [$caKey, $caPem] = self::generateSelfSigned(
            ['commonName' => 'Primary CA'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [, $leafPem] = self::generateSigned(
            $caPem,
            $caKey,
            ['commonName' => 'ignored'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\n"
            . "subjectAltName=DNS:localhost\ncrlDistributionPoints=URI:http://crl.example.test/ca.crl",
            2,
        );
        [$otherKey, $otherPem] = self::generateSelfSigned(
            ['commonName' => 'Unrelated CA'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        $otherData = CertificateData::fromPem($otherPem);
        $unrelatedCrl = self::createCrl($otherKey, $otherData, [], $now - 60, $now + 3600, 1);
        $caData = CertificateData::fromPem($caPem);
        $applicableCrl = self::createCrl($caKey, $caData, [], $now - 60, $now + 3600, 1);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);
        $failingFetcher = static fn (string $url): ?string => null;

        try {
            CertificateValidator::fromPem(
                $caPem,
                [$unrelatedCrl],
                [],
                $failingFetcher,
                true,
                allowInsecureRevocationUrls: true,
            )->validate($message, 'localhost');
            self::fail('Unrelated static CRL must not satisfy strict revocation');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        try {
            CertificateValidator::fromPem($caPem, [], [], null, true)->validate($message, 'localhost');
            self::fail('Strict revocation must fail closed without evidence');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        CertificateValidator::fromPem($caPem, [$applicableCrl], [], null, true)->validate($message, 'localhost');
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function keyUpdateRequiresAckAndDecryptsReorderedOldPhasePackets(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);
        $this->exchangeQuic($client, $server, $client->start());

        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, 'old-phase-data', true);
        $oldPhaseDatagram = $client->flush();
        self::assertNotEmpty($oldPhaseDatagram);

        $update = $client->sendKeyUpdate();
        self::assertNotEmpty($update);

        try {
            $client->sendKeyUpdate();
            self::fail('A second KeyUpdate must wait for ACK of the previous one');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        foreach ($update as $datagram) {
            $server->receiveDatagram($datagram);
        }

        foreach ($oldPhaseDatagram as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertSame('old-phase-data', $server->receivedStreamData($streamId));
        self::assertTrue($server->isStreamFinished($streamId));
    }

    #[Test]
    public function keyUpdateQueuedBehindCongestionIsEncryptedWithOldKeys(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);
        $this->exchangeQuic($client, $server, $client->start());

        $streamId = $client->openBidirectionalStream();
        $payload = \str_repeat('0123456789', 2000);
        $client->writeStream($streamId, $payload, true);
        $firstBatch = $client->flush();
        self::assertNotEmpty($firstBatch);

        $updateDatagrams = $client->sendKeyUpdate();
        $crypto = self::cryptoState($client);

        if ($updateDatagrams === []) {
            self::assertTrue($crypto->isKeyUpdateQueued());
            self::assertFalse($crypto->applicationKeyPhase());
        }

        foreach ($firstBatch as $datagram) {
            $server->receiveDatagram($datagram);
        }

        $acks = $server->onTimeout(\microtime(true) + 5.0);

        foreach ($updateDatagrams as $datagram) {
            $server->receiveDatagram($datagram);
        }

        foreach ($acks as $datagram) {
            $out = $client->receiveDatagram($datagram);
            foreach ($out as $wire) {
                $server->receiveDatagram($wire);
            }
        }

        for ($round = 0; $round < 100; $round++) {
            $toServer = $client->flush();

            if ($toServer === [] && $client->pendingSendFrameCount() === 0) {
                break;
            }

            $toClient = [];

            foreach ($toServer as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }

            $toClient = [...$toClient, ...$server->onTimeout(\microtime(true) + 5.0)];

            foreach ($toClient as $datagram) {
                $client->receiveDatagram($datagram);
            }
        }

        self::assertFalse($server->isClosed());
        self::assertSame($payload, $server->receivedStreamData($streamId));
    }

    #[Test]
    public function keyUpdateAndReservedBitsViolationsCloseConnection(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);
        $this->exchangeQuic($client, $server, $client->start());

        $payload = FrameCodec::encode(new PingFrame()) . FrameCodec::encode(new PaddingFrame(32));
        $packet = new ShortPacket($server->localConnectionId(), 1, $payload, 4, false, false, 1);
        $wire = PacketCipher::protect($packet, self::clientApplicationSecrets($client)->clientKeys);
        $server->receiveDatagram($wire);

        self::assertTrue($server->isClosed());
        self::assertSame(0x0A, $server->closeErrorCode());
    }

    #[Test]
    public function transportParameterValidationRejectsInvalidValuesAndClientServerOnlyParameters(): void
    {
        $invalid = [
            self::tpParameter(TransportParameters::MAX_UDP_PAYLOAD_SIZE, VarInt::encode(0)),
            self::tpParameter(TransportParameters::MAX_UDP_PAYLOAD_SIZE, VarInt::encode(1199)),
            self::tpParameter(TransportParameters::ACK_DELAY_EXPONENT, VarInt::encode(21)),
            self::tpParameter(TransportParameters::ACTIVE_CONNECTION_ID_LIMIT, VarInt::encode(1)),
            self::tpParameter(TransportParameters::MAX_ACK_DELAY, VarInt::encode(16_384)),
            self::tpParameter(TransportParameters::INITIAL_MAX_STREAMS_BIDI, VarInt::encode(1_152_921_504_606_846_977)),
            self::tpParameter(TransportParameters::ORIGINAL_DESTINATION_CONNECTION_ID, 'odcid'),
        ];

        foreach ($invalid as $index => $encoded) {
            try {
                TransportParameters::decode($encoded, $index === 6 ? 'client' : null);
                self::fail('Invalid transport parameters must be rejected: ' . $index);
            } catch (QuicException $exception) {
                self::assertSame(0x08, $exception->transportErrorCode());
            }
        }

        $serverOnly = self::tpParameter(TransportParameters::STATELESS_RESET_TOKEN, \str_repeat("\x01", 16));

        try {
            TransportParameters::decode($serverOnly, 'client');
            self::fail('Client transport parameters must reject server-only parameters');
        } catch (QuicException $exception) {
            self::assertSame(0x08, $exception->transportErrorCode());
        }

        TransportParameters::decode(self::tpParameter(TransportParameters::INITIAL_SOURCE_CONNECTION_ID, 'clientid'), 'client');
    }

    #[Test]
    public function serverRejectsClientTransportParameterInitialSourceMismatch(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $parameters = TransportParameters::defaults(new ConnectionId('wrong-source'));
        $client = QuicConnection::client($parameters, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);

        try {
            $this->exchangeQuic($client, $server, $client->start());
            self::fail('Mismatched client initial_source_connection_id must fail the handshake');
        } catch (QuicException $exception) {
            self::assertSame(0x08, $exception->transportErrorCode());
        }

        self::assertTrue($server->isClosed());
        self::assertSame(0x08, $server->closeErrorCode());
    }

    #[Test]
    public function serverStatelessRetryDoesNotCreateConnectionsBeforeTokenValidation(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: true, maxConnections: 1);
        $server->start();
        $serverAddress = $server->getAddress();
        $client = QuicConnection::client(insecure: true);
        $socket = new UdpSocket('127.0.0.1:0');
        $state = new class () {
            public bool $forwarding = false;

            /** @var list<string> */
            public array $responses = [];
        };

        $socket->onDatagram(static function (UdpDatagram $datagram) use ($state, $client, $socket, $serverAddress): void {
            if (!$state->forwarding) {
                $state->responses[] = $datagram->data;

                return;
            }

            foreach ($client->receiveDatagram($datagram->data) as $wire) {
                $socket->sendTo($wire, $serverAddress);
            }

            foreach ($client->flush() as $wire) {
                $socket->sendTo($wire, $serverAddress);
            }
        });
        $socket->start();

        try {
            foreach ($client->start() as $wire) {
                $socket->sendTo($wire, $serverAddress);
            }

            $this->waitForEventLoop(static function () use ($state): bool {
                return $state->responses !== [];
            }, 1.0);
            self::assertSame([], $server->connections());
            $retry = PacketCodec::decode($state->responses[0]);
            self::assertInstanceOf(RetryPacket::class, $retry);

            $state->forwarding = true;

            foreach ($client->receiveDatagram($state->responses[0]) as $wire) {
                $socket->sendTo($wire, $serverAddress);
            }

            $this->waitForEventLoop(static function () use ($client, $server): bool {
                return $client->isConnected() && self::connectionCount($server) === 1;
            }, 2.0);
        } finally {
            $socket->stop();
            $server->stop();
        }
    }

    #[Test]
    public function streamFinalSizeOutOfOrderFinResetAndDirectionErrors(): void
    {
        $parameters = new TransportParameters(
            initialMaxData: 20,
            initialMaxStreamDataBidiLocal: 20,
            initialMaxStreamDataBidiRemote: 20,
            initialMaxStreamDataUni: 20,
            initialMaxStreamsBidi: 2,
            initialMaxStreamsUni: 2,
        );
        $receiver = new ConnectionStreamState(false);
        $receiver->initializeReceiveLimits($parameters);
        $events = [];
        $receiver->onStreamData(static function (int $id, string $data, bool $fin) use (&$events): void {
            $events[] = [$id, $data, $fin];
        });
        $receiver->handleStreamFrame(new StreamFrame(0, 5, 'world', true));
        self::assertSame([], $events);
        self::assertFalse($receiver->isStreamFinished(0));
        $receiver->handleStreamFrame(new StreamFrame(0, 0, 'hello', false));
        self::assertSame([[0, 'helloworld', true]], $events);
        self::assertTrue($receiver->isStreamFinished(0));

        $receiver->handleStreamFrame(new StreamFrame(2, 0, 'abcdef', false));

        try {
            $receiver->handleResetStream(2, 1, 3);
            self::fail('RESET_STREAM final size smaller than received data must fail');
        } catch (QuicException $exception) {
            self::assertSame(0x06, $exception->transportErrorCode());
        }

        try {
            $receiver->handleResetStream(2, 1, 100);
            self::fail('RESET_STREAM final size above flow control must fail');
        } catch (QuicException $exception) {
            self::assertSame(0x03, $exception->transportErrorCode());
        }

        $client = new ConnectionStreamState(true);
        $client->initializeReceiveLimits($parameters);

        try {
            $client->handleStreamFrame(new StreamFrame(2, 0, 'invalid-direction'));
            self::fail('Peer STREAM on locally initiated unidirectional stream must fail');
        } catch (QuicException $exception) {
            self::assertSame(0x05, $exception->transportErrorCode());
        }

        $client->handleStreamFrame(new StreamFrame(3, 0, 'peer-uni'));
        $client->handleMaxStreamData(2, 100);

        try {
            $client->handleMaxStreamData(3, 100);
            self::fail('Peer must not send receiver control frames on its own unidirectional stream');
        } catch (QuicException $exception) {
            self::assertSame(0x05, $exception->transportErrorCode());
        }

        try {
            $client->handleStopSending(3, 1);
            self::fail('Peer must not send STOP_SENDING on its own unidirectional stream');
        } catch (QuicException $exception) {
            self::assertSame(0x05, $exception->transportErrorCode());
        }
    }

    #[Test]
    public function ackValidationRecoveryPeriodRttAndUntimedPto(): void
    {
        $congestion = new CongestionController(12_000, 1200);
        $pacer = new Pacer();
        $queue = static function (int $level, array $frames): void {
        };
        $flush = static function (?float $now): void {
        };
        $retransmitLevel = static fn (int $level): int => $level;
        $recovery = new ConnectionLossRecovery($congestion, $pacer, $queue, $flush, $retransmitLevel);
        $recovery->recordSent(2, 0, 100.0, 1200, [], 2);
        $recovery->recordSent(2, 1, 100.0, 1200, [], 2);

        try {
            $recovery->acknowledge(2, new AckFrame(5, 0, 0), 101.0);
            self::fail('ACK for unsent packet number must be rejected');
        } catch (QuicException $exception) {
            self::assertSame(0x0A, $exception->transportErrorCode());
        }

        try {
            $recovery->acknowledge(2, new AckFrame(1, 0, 2), 101.0);
            self::fail('ACK first range exceeding largest must be rejected');
        } catch (QuicException $exception) {
            self::assertSame(0x07, $exception->transportErrorCode());
        }

        $recovery->recordSent(2, 3, 100.0, 1200, [], 2);

        try {
            $recovery->acknowledge(2, new AckFrame(3, 0, 0, [['gap' => 0, 'length' => 10]]), 101.0);
            self::fail('ACK range underflow must be rejected');
        } catch (QuicException $exception) {
            self::assertSame(0x07, $exception->transportErrorCode());
        }

        $controller = new CongestionController(12_000, 1200);
        $controller->onCongestionEvent();
        $afterFirst = $controller->window();
        $controller->onCongestionEvent();
        self::assertSame($afterFirst, $controller->window());

        $untimedRecovery = new ConnectionLossRecovery($congestion, $pacer, $queue, $flush, $retransmitLevel);
        $untimedRecovery->recordSent(0, 0, null, 1200, [], 0);
        $untimedRecovery->onTimeout(50.0, 0.025);
        self::assertSame(0, $untimedRecovery->packetsLost());
        $untimedRecovery->onTimeout(50.010, 0.025);
        self::assertSame(0, $untimedRecovery->packetsLost());
        $untimedRecovery->onTimeout(50.030, 0.025);
        self::assertGreaterThan(0, $untimedRecovery->packetsLost());

        $rttRecovery = new ConnectionLossRecovery($congestion, $pacer, $queue, $flush, $retransmitLevel);
        $rttRecovery->recordSent(2, 0, 1.0, 1200, [], 2);
        $rttRecovery->acknowledge(2, new AckFrame(0, 0, 0), 3.0);
        self::assertEqualsWithDelta(2.0, $rttRecovery->smoothedRtt(), 0.0001);
        $rttRecovery->recordSent(2, 1, 4.0, 1200, [], 2);
        $rttRecovery->acknowledge(2, new AckFrame(1, 0, 0), 5.0);
        self::assertLessThan(2.0, $rttRecovery->smoothedRtt());
    }

    #[Test]
    public function flowControlUpdateIsRetransmittedAfterLoss(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $parameters = new TransportParameters(
            initialMaxData: 10,
            initialMaxStreamDataBidiLocal: 10,
            initialMaxStreamDataBidiRemote: 10,
            initialMaxStreamDataUni: 10,
            initialMaxStreamsBidi: 10,
            initialMaxStreamsUni: 10,
        );
        $client = QuicConnection::client($parameters, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, $parameters, requireRetry: false);
        $this->exchangeQuic($client, $server, $client->start());

        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, '0123456789', true);

        foreach ($client->flush() as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertSame('0123456789', $server->receivedStreamData($streamId));
        self::assertSame('0123456789', $server->consumeStreamData($streamId));
        $dropped = $server->flush();
        self::assertNotEmpty($dropped);
        $retransmitted = $server->retransmitUnacked();
        self::assertNotEmpty($retransmitted);

        foreach ($retransmitted as $datagram) {
            $client->receiveDatagram($datagram);
        }

        $client->writeStream($streamId, 'abcdefghij', false);
        self::assertNotEmpty($client->flush());
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function connectionIdValidationRetireAndStatelessResetTokens(): void
    {
        $path = new ConnectionPathState();
        $path->setActiveConnectionIdLimit(2);
        $active = new ConnectionId('active-0');
        $path->registerActivePeerConnection($active, \str_repeat("\x00", 16));
        $cid1 = new ConnectionId('peer-one');
        $cid2 = new ConnectionId('peer-two');
        $token1 = \str_repeat("\x01", 16);
        $token2 = \str_repeat("\x02", 16);
        $path->handleNewConnectionId(1, $cid1, $token1, 0);

        try {
            $path->handleNewConnectionId(1, $cid2, $token1, 0);
            self::fail('Duplicate sequence with different CID must be rejected');
        } catch (QuicException $exception) {
            self::assertSame(0x0A, $exception->transportErrorCode());
        }

        try {
            $path->handleNewConnectionId(0, $cid2, $token2, 0);
            self::fail('Active sequence reuse with different CID must be rejected');
        } catch (QuicException $exception) {
            self::assertSame(0x0A, $exception->transportErrorCode());
        }

        $path->handleNewConnectionId(2, $cid2, $token2, 0);
        self::assertSame([1], $path->takeRetiredPeerSequences());
        $rotation = $path->rotatePeerConnectionId();
        self::assertNotNull($rotation);
        self::assertTrue($rotation['connectionId']->equals($cid2));
        self::assertSame($token2, $path->activePeerToken());

        [$privateKey, $certificatePem] = self::generateCertificate();
        $secret = \str_repeat("\x55", 32);
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, statelessResetSecret: $secret, requireRetry: false);
        $this->exchangeQuic($client, $server, $client->start());
        $server->issueNewConnectionId();
        $newCidWire = $server->flush();
        self::assertNotEmpty($newCidWire);
        $newCidFrames = $this->decodeDatagrams($newCidWire, self::clientApplicationSecrets($client)->serverKeys, $client->localConnectionId()->length());
        $newCidFrame = null;

        foreach ($newCidFrames as $frame) {
            if ($frame instanceof NewConnectionIdFrame) {
                $newCidFrame = $frame;
            }
        }

        self::assertInstanceOf(NewConnectionIdFrame::class, $newCidFrame);
        self::assertSame(
            StatelessReset::createToken($secret, $newCidFrame->connectionId->bytes),
            $newCidFrame->statelessResetToken,
        );

        foreach ($newCidWire as $datagram) {
            $client->receiveDatagram($datagram);
        }

        $client->rotatePeerConnectionId();
        self::assertSame($newCidFrame->statelessResetToken, $client->statelessResetToken());
    }

    #[Test]
    public function packetCipherValidatesRawArgumentsAndReturnsKeyPhase(): void
    {
        $dcid = ConnectionId::fromHex('0102030405060708');
        $scid = ConnectionId::fromHex('1112131415161718');
        $keys = InitialSecrets::derive($dcid)->clientKeys();
        $header = PacketCodec::longHeaderBytes(LongPacketType::Initial, PacketCodec::VERSION_1, $dcid, $scid, '', 0, 4, 32 + 16);
        $payload = \str_repeat('a', 32);

        foreach ([-1, \Renesans\Quic\PacketNumber::MAX + 1] as $packetNumber) {
            try {
                PacketCipher::protectRaw($header, $payload, $packetNumber, 4, true, $keys);
                self::fail('Out-of-range packet number must be rejected');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([0, 5] as $length) {
            try {
                PacketCipher::protectRaw($header, $payload, 0, $length, true, $keys);
                self::fail('Invalid packet number length must be rejected');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            PacketCipher::protectRaw('', $payload, 0, 4, true, $keys);
            self::fail('Header shorter than packet number must be rejected');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $valid = new ShortPacket($dcid, 9, \str_repeat('q', 32), 4, true, true, 0);
        $protected = PacketCipher::protect($valid, $keys);
        $raw = PacketCipher::openRaw($protected, $keys, $dcid->length());
        self::assertTrue($raw['keyPhase']);
        self::assertSame(0, $raw['reservedBits']);

        $reserved = new ShortPacket($dcid, 9, \str_repeat('q', 32), 4, true, false, 1);
        $reservedProtected = PacketCipher::protect($reserved, $keys);

        try {
            PacketCipher::openRaw($reservedProtected, $keys, $dcid->length());
            self::fail('Non-zero reserved bits must be rejected');
        } catch (QuicException $exception) {
            self::assertSame(0x0A, $exception->transportErrorCode());
        }
    }

    #[Test]
    public function ticketLifetimeExpiryObfuscatedAgeAndSharedStorage(): void
    {
        try {
            new NewSessionTicket(604_801);
            self::fail('Ticket lifetime must not exceed 7 days');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $psk = \str_repeat("\x33", 32);
        $ticket = new ClientResumptionTicket('ticket-1', $psk, 0, null, 123, 1000, 900);
        self::assertSame(5123, $ticket->obfuscatedAge(905));
        self::assertFalse($ticket->isExpired(999));
        self::assertTrue($ticket->isExpired(1000));

        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new ServerTicketStore(null, $clock);

        try {
            $store->store('too-long', $psk, 604_801);
            self::fail('Ticket store lifetime must not exceed 7 days');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $store->store('ticket-a', $psk, 10, 100, 7);
        $now = 1009;
        self::assertNotNull($store->get('ticket-a'));
        $now = 1010;
        self::assertNull($store->get('ticket-a'));

        $storage = new class () implements SessionTicketStorage {
            /** @var array<string, array{psk: string, expiresAt: int, issuedAt: int, ageAdd: int, maxEarlyData: int, earlyDataUsed: bool}> */
            public array $entries = [];

            /**
             * @return array{psk: string, expiresAt: int, issuedAt: int, ageAdd: int, maxEarlyData: int, earlyDataUsed: bool}|null
             */
            public function get(string $ticket): ?array
            {
                return $this->entries[$ticket] ?? null;
            }

            /**
             * @param array{psk: string, expiresAt: int, issuedAt: int, ageAdd: int, maxEarlyData: int, earlyDataUsed: bool} $entry
             */
            public function put(string $ticket, array $entry): void
            {
                $this->entries[$ticket] = $entry;
            }

            public function delete(string $ticket): void
            {
                unset($this->entries[$ticket]);
            }
        };
        $now = 2000;
        $cache = new InMemoryEarlyDataReplayCache($clock);
        $workerA = new ServerTicketStore($cache, $clock, false, $storage);
        $workerB = new ServerTicketStore($cache, $clock, false, $storage);
        $workerA->store('shared-ticket', $psk, 120, 4096);
        self::assertNotNull($workerB->get('shared-ticket'));
        self::assertTrue($workerA->consumeEarlyData('shared-ticket'));
        self::assertFalse($workerB->consumeEarlyData('shared-ticket'));
        self::assertNotNull($workerB->get('shared-ticket'));
    }

    #[Test]
    public function mutualTlsResumptionRequestsAndVerifiesClientCertificate(): void
    {
        [$caKey, $caPem] = self::generateSelfSigned(
            ['commonName' => 'mTLS CA'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [$serverKey, $serverPem] = self::generateSigned(
            $caPem,
            $caKey,
            ['commonName' => 'localhost'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:localhost",
            2,
        );
        [$clientKey, $clientPem] = self::generateSigned(
            $caPem,
            $caKey,
            ['commonName' => 'client'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=clientAuth",
            3,
        );
        $validator = CertificateValidator::fromPem($caPem);
        $store = new ServerTicketStore();
        $serverParameters = TransportParameters::defaults(new ConnectionId('server'))->encode();
        $clientParameters = TransportParameters::defaults(new ConnectionId('client'))->encode();

        $serverA = new Tls13Server($serverKey, $serverPem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters, $validator, $store);
        $clientA = new Tls13Client('h3', $clientParameters, $validator, 'localhost', $clientKey, $clientPem, CertificateVerify::ECDSA_SECP256R1_SHA256, null, false);
        $this->tlsHandshake($clientA, $serverA);
        self::assertTrue($clientA->isComplete());
        self::assertTrue($serverA->isComplete());

        $issued = $serverA->issueNewSessionTicket(3600, 42, 0);
        $clientA->receive($issued->encode());
        $ticket = $clientA->resumptionTicket();
        self::assertNotNull($ticket);
        self::assertSame(42, $ticket->ageAdd);
        self::assertNotNull($ticket->expiresAt);

        $serverB = new Tls13Server($serverKey, $serverPem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters, $validator, $store);
        $clientB = new Tls13Client('h3', $clientParameters, $validator, 'localhost', $clientKey, $clientPem, CertificateVerify::ECDSA_SECP256R1_SHA256, $ticket, false);
        $outputs = $this->tlsHandshakeWithOutputs($clientB, $serverB, true);
        self::assertTrue($clientB->isComplete());
        self::assertTrue($serverB->isComplete());
        self::assertNotNull($serverB->clientCertificate());
        $types = \array_map(static fn (HandshakeMessage $message): string => $message->type->name, $outputs[1]->messages ?? []);
        self::assertContains('CERTIFICATE_REQUEST', $types);
        self::assertNotContains('CERTIFICATE', $types);

        $serverC = new Tls13Server($serverKey, $serverPem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters, $validator, $store);
        $clientC = new Tls13Client('h3', $clientParameters, $validator, 'localhost', null, null, CertificateVerify::ECDSA_SECP256R1_SHA256, $ticket, false);

        try {
            $this->tlsHandshake($clientC, $serverC);
            self::fail('mTLS resumption without a client certificate must fail');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function tlsComplianceDuplicateExtensionsLegacyFieldsSignatureAlgorithmsAndPskModes(): void
    {
        try {
            ExtensionCodec::decodeAll(ExtensionCodec::encodeAll([
                new TlsExtension(ExtensionType::ALPN, ''),
                new TlsExtension(ExtensionType::ALPN, ''),
            ]));
            self::fail('Duplicate TLS extensions must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $clientHello = new ClientHello(random: \str_repeat("\x11", 32), legacyVersion: 0x0304);

        try {
            ClientHello::fromMessage($clientHello->toMessage());
            self::fail('Invalid ClientHello legacy version must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $badCompression = new ClientHello(random: \str_repeat("\x11", 32), compressionMethods: "\0\1");

        try {
            ClientHello::fromMessage($badCompression->toMessage());
            self::fail('Non-null ClientHello compression must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [$privateKey, $certificatePem] = self::generateCertificate();
        $tlsServer = new Tls13Server($privateKey, $certificatePem);
        $keyPair = X25519::generate();
        $hello = new ClientHello(
            random: \str_repeat("\x22", 32),
            sessionId: \str_repeat("\x33", 32),
            extensions: [
                Tls13Extensions::supportedVersionsClient(),
                Tls13Extensions::supportedGroups(),
                Tls13Extensions::signatureAlgorithms([CertificateVerify::ED25519]),
                Tls13Extensions::keyShareClient($keyPair->publicKey),
                Tls13Extensions::alpn(['h3']),
                Tls13Extensions::quicTransportParameters(TransportParameters::defaults(new ConnectionId('client'))->encode()),
            ],
        );

        try {
            $tlsServer->receive($hello->toMessage()->encode());
            self::fail('Server must reject ClientHello not offering its signature scheme');
        } catch (QuicException $exception) {
            self::assertStringContainsString('signature', \strtolower($exception->getMessage()));
        }

        $client = new Tls13Client(insecure: true);
        $clientStart = $client->start();
        $clientHelloDecoded = ClientHello::fromMessage($clientStart->messages[0]);
        $serverHello = new ServerHello(
            random: \str_repeat("\x44", 32),
            sessionId: $clientHelloDecoded->sessionId,
            compressionMethod: 1,
            extensions: [
                Tls13Extensions::supportedVersionsServer(),
                Tls13Extensions::keyShareServer(X25519::generate()->publicKey),
            ],
        );

        try {
            $client->receive($serverHello->toMessage()->encode());
            self::fail('Client must reject ServerHello compression method 1');
        } catch (QuicException $exception) {
            self::assertStringContainsString('compression', \strtolower($exception->getMessage()));
        }

        $serverParameters = TransportParameters::defaults(new ConnectionId('server'))->encode();
        $clientParameters = TransportParameters::defaults(new ConnectionId('client'))->encode();
        $store = new ServerTicketStore();
        $baseServer = new Tls13Server($privateKey, $certificatePem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters, null, $store);
        $baseClient = new Tls13Client('h3', $clientParameters, insecure: true);
        $this->tlsHandshake($baseClient, $baseServer);
        $baseClient->receive($baseServer->issueNewSessionTicket(3600, 0, 0)->encode());
        $ticket = $baseClient->resumptionTicket();
        self::assertNotNull($ticket);

        $offeringClient = new Tls13Client('h3', $clientParameters, resumptionTicket: $ticket, insecure: true);
        $offeringMessage = $offeringClient->start()->messages[0];
        $offeringHello = ClientHello::fromMessage($offeringMessage);
        $filtered = \array_values(\array_filter(
            $offeringHello->extensions,
            static fn (TlsExtension $extension): bool => $extension->type !== ExtensionType::PSK_KEY_EXCHANGE_MODES,
        ));
        $withoutModes = new ClientHello(
            random: $offeringHello->random,
            sessionId: $offeringHello->sessionId,
            cipherSuites: $offeringHello->cipherSuites,
            compressionMethods: $offeringHello->compressionMethods,
            extensions: $filtered,
            legacyVersion: $offeringHello->legacyVersion,
        );
        $fallbackServer = new Tls13Server($privateKey, $certificatePem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters, null, $store);
        $outputs = $fallbackServer->receive($withoutModes->encode());
        $messageTypes = \array_map(static fn (HandshakeMessage $message): string => $message->type->name, $outputs[1]->messages ?? []);
        self::assertContains('CERTIFICATE', $messageTypes);
        self::assertNotContains('PRE_SHARED_KEY', $messageTypes);
    }

    #[Test]
    public function serverSendsCertificateChainBundle(): void
    {
        [$rootKey, $rootPem] = self::generateSelfSigned(
            ['commonName' => 'Root CA'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [$intermediateKey, $intermediatePem] = self::generateSigned(
            $rootPem,
            $rootKey,
            ['commonName' => 'Intermediate CA'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
            10,
        );
        [$leafKey, $leafPem] = self::generateSigned(
            $intermediatePem,
            $intermediateKey,
            ['commonName' => 'localhost'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:localhost",
            2,
        );
        $serverParameters = TransportParameters::defaults(new ConnectionId('server'))->encode();
        $clientParameters = TransportParameters::defaults(new ConnectionId('client'))->encode();
        $validator = CertificateValidator::fromPem($rootPem);
        $server = new Tls13Server($leafKey, $leafPem . $intermediatePem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters);
        $client = new Tls13Client('h3', $clientParameters, $validator, 'localhost');
        $this->tlsHandshake($client, $server);
        $certificate = $client->serverCertificate();
        self::assertNotNull($certificate);
        self::assertCount(2, $certificate->entries);
        self::assertSame(X509::derFromPem($intermediatePem), $certificate->entries[1]->certificate);

        $serverArray = new Tls13Server($leafKey, [$leafPem, $intermediatePem], CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters);
        $clientArray = new Tls13Client('h3', $clientParameters, $validator, 'localhost');
        $this->tlsHandshake($clientArray, $serverArray);
        $arrayCertificate = $clientArray->serverCertificate();
        self::assertNotNull($arrayCertificate);
        self::assertCount(2, $arrayCertificate->entries);
    }

    #[Test]
    public function closingStateRepeatsConnectionCloseAndSupportsHandshakeLevelClose(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);
        $this->exchangeQuic($client, $server, $client->start());

        $closeDatagrams = $server->close(0x123, 'bye');
        self::assertNotEmpty($closeDatagrams);
        self::assertTrue($server->isClosed());
        $serverKeys = self::clientApplicationSecrets($client)->serverKeys;
        $repeat = $server->receiveDatagram('ignored-peer-packet');
        self::assertCount(1, $repeat);
        $frames = $this->decodeDatagrams($repeat, $serverKeys, $client->localConnectionId()->length());
        $closeFrames = \array_values(\array_filter($frames, static fn (Frame $frame): bool => $frame instanceof ConnectionCloseFrame));
        self::assertCount(1, $closeFrames);
        self::assertSame(0x123, $closeFrames[0]->errorCode);

        $client2 = QuicConnection::client(insecure: true);
        $server2 = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);

        foreach ($client2->start() as $datagram) {
            $server2->receiveDatagram($datagram);
        }

        self::assertFalse($server2->isConnected());
        $handshakeClose = $server2->close(0x42, 'handshake-close');
        self::assertNotEmpty($handshakeClose);
        $serverTls = self::tlsServer($server2);
        $handshakeSecrets = $serverTls->handshakeSecrets();
        self::assertNotNull($handshakeSecrets);
        $handshakeFrames = $this->decodeDatagrams($handshakeClose, $handshakeSecrets->serverKeys, 0);
        $handshakeCloseFrames = \array_values(\array_filter($handshakeFrames, static fn (Frame $frame): bool => $frame instanceof ConnectionCloseFrame));
        self::assertCount(1, $handshakeCloseFrames);
        self::assertSame(0x42, $handshakeCloseFrames[0]->errorCode);
    }

    #[Test]
    public function injectedClockDrivesTimeoutsRecoveryAndClosingDeadline(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $client = QuicConnection::client(insecure: true, clock: $clock);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false, clock: $clock);
        $this->exchangeQuic($client, $server, $client->start());

        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, 'clock-data', true);
        self::assertNotEmpty($client->flush());

        $now = 1001.0;
        $retransmitted = $client->onTimeout();
        self::assertNotEmpty($retransmitted);

        foreach ($retransmitted as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertSame('clock-data', $server->receivedStreamData($streamId));

        $client->close(0x42, 'clock-close', false);
        self::assertFalse($client->isDrainingComplete($now));
        $remaining = $client->nextTimeout($now);
        self::assertNotNull($remaining);
        self::assertGreaterThan(0.0, $remaining);
        $now += 10.0;
        self::assertTrue($client->isDrainingComplete($now));

        $idleNow = 2000.0;
        $idleClock = static function () use (&$idleNow): float {
            return $idleNow;
        };
        $idleParameters = TransportParameters::defaults();
        $idleParameters->maxIdleTimeout = 1000;
        $idleClient = QuicConnection::client($idleParameters, insecure: true, clock: $idleClock);
        $idleServer = QuicConnection::server($certificatePem, $privateKey, requireRetry: false, clock: $idleClock);
        $this->exchangeQuic($idleClient, $idleServer, $idleClient->start());
        $idleNow = 2002.0;
        self::assertSame([], $idleClient->onTimeout());
        self::assertTrue($idleClient->isClosed());
    }

    #[Test]
    public function serverDatagramHandlerErrorsCloseConnectionAndLog(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        [$privateKey, $certificatePem] = self::generateCertificate();
        $logFile = \tempnam(\sys_get_temp_dir(), 'quic-error-log-');
        self::assertIsString($logFile);
        $previousLog = \ini_get('error_log');
        \ini_set('error_log', $logFile);

        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: false);
        $server->onConnection(static function (QuicConnection $connection): void {
            throw new \RuntimeException('callback-boom');
        });
        $server->start();
        $client = new QuicClient('127.0.0.1:0');

        try {
            $connection = $client->connect($server->getAddress(), insecure: true);
            $this->waitForEventLoop(static function () use ($connection): bool {
                return $connection->isClosed();
            }, 2.0);
            self::assertTrue($server->isRunning());
            self::assertTrue($connection->isClosed());
            self::assertSame([], $server->connections());
            $log = \file_get_contents($logFile);
            self::assertIsString($log);
            self::assertStringContainsString('callback-boom', $log);
            self::assertStringContainsString('QUIC server aborted connection', $log);
        } finally {
            $client->stop();
            $server->stop();

            if (\is_string($previousLog)) {
                \ini_set('error_log', $previousLog);
            } else {
                \ini_set('error_log', '');
            }

            @\unlink($logFile);
        }
    }

    #[Test]
    public function pendingMigrationChallengeRetriesOnlyToCandidateAddress(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        [$privateKey, $certificatePem] = self::generateCertificate();
        $now = \microtime(true);
        $clock = static function () use (&$now): float {
            return $now;
        };
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: false, clock: $clock);
        $serverConnection = null;
        $server->onConnection(static function (QuicConnection $connection) use (&$serverConnection): void {
            $serverConnection = $connection;
        });
        $server->start();
        $serverAddress = $server->getAddress();
        $client = QuicConnection::client(insecure: true);
        $oldSocket = new UdpSocket('127.0.0.1:0');
        $oldDatagrams = [];
        $oldFlags = new class () {
            public bool $forward = true;
        };
        $oldSocket->onDatagram(static function (UdpDatagram $datagram) use (&$oldDatagrams, $oldFlags, $client, $oldSocket, $serverAddress): void {
            $oldDatagrams[] = $datagram->data;

            if (!$oldFlags->forward) {
                return;
            }

            foreach ($client->receiveDatagram($datagram->data) as $wire) {
                $oldSocket->sendTo($wire, $serverAddress);
            }

            foreach ($client->flush() as $wire) {
                $oldSocket->sendTo($wire, $serverAddress);
            }
        });
        $oldSocket->start();

        try {
            foreach ($client->start() as $wire) {
                $oldSocket->sendTo($wire, $serverAddress);
            }

            $this->waitForEventLoop(static function () use ($client, &$serverConnection): bool {
                return $client->isConnected()
                    && $client->isHandshakeConfirmed()
                    && $serverConnection instanceof QuicConnection
                    && $serverConnection->isConnected();
            }, 2.0);
            $oldPeer = $oldSocket->getAddress();
            self::assertSame($oldPeer, \array_key_first($server->connections()));
            $oldCount = \count($oldDatagrams);
            $oldFlags->forward = false;
            $serverKeys = self::clientApplicationSecrets($client)->serverKeys;
            $clientDcidLength = $client->localConnectionId()->length();

            $newSocket = new UdpSocket('127.0.0.1:0');
            $candidateDatagrams = [];
            $newSocket->onDatagram(static function (UdpDatagram $datagram) use (&$candidateDatagrams): void {
                $candidateDatagrams[] = $datagram->data;
            });
            $newSocket->start();
            $newPeer = $newSocket->getAddress();
            $streamId = $client->openBidirectionalStream();
            $client->writeStream($streamId, 'migrate-retry', true);

            foreach ($client->flush() as $wire) {
                $newSocket->sendTo($wire, $serverAddress);
            }

            $this->waitForEventLoop(static function () use (&$candidateDatagrams, $serverKeys, $clientDcidLength): bool {
                foreach ($candidateDatagrams as $datagram) {
                    $frames = FrameCodec::decodeAll(PacketCipher::openRaw($datagram, $serverKeys, $clientDcidLength, false)['payload']);

                    foreach ($frames as $frame) {
                        if ($frame instanceof PathChallengeFrame) {
                            return true;
                        }
                    }
                }

                return false;
            }, 2.0);
            self::assertNotNull($serverConnection);
            self::assertFalse($serverConnection->isPathValidated());
            $candidateCount = \count($candidateDatagrams);

            foreach ($candidateDatagrams as $datagram) {
                $frames = FrameCodec::decodeAll(PacketCipher::openRaw($datagram, $serverKeys, $clientDcidLength, false)['payload']);
                self::assertNotContains(true, \array_map(static fn (Frame $frame): bool => $frame instanceof StreamFrame, $frames));
            }

            $now += 0.12;

            $this->waitForEventLoop(static function () use (&$candidateDatagrams, $candidateCount): bool {
                return \count($candidateDatagrams) > $candidateCount;
            }, 1.0);
            $challengeCount = 0;

            foreach (\array_slice($candidateDatagrams, $candidateCount) as $datagram) {
                $frames = FrameCodec::decodeAll(PacketCipher::openRaw($datagram, $serverKeys, $clientDcidLength, false)['payload']);

                foreach ($frames as $frame) {
                    if ($frame instanceof PathChallengeFrame) {
                        $challengeCount++;
                    }
                }
            }

            self::assertGreaterThan(0, $challengeCount);

            foreach (\array_slice($oldDatagrams, $oldCount) as $datagram) {
                $frames = FrameCodec::decodeAll(PacketCipher::openRaw($datagram, $serverKeys, $clientDcidLength, false)['payload']);

                foreach ($frames as $frame) {
                    self::assertNotInstanceOf(PathChallengeFrame::class, $frame);
                }
            }

            $now += 2.0;
            $this->waitForEventLoop(static function (): bool {
                return false;
            }, 0.2, true);
            $pendingProperty = new \ReflectionProperty(QuicServer::class, 'pendingMigrations');
            self::assertSame([], $pendingProperty->getValue($server));
            self::assertFalse($serverConnection->isClosed());
            self::assertArrayHasKey($oldPeer, $server->connections());
            self::assertArrayNotHasKey($newPeer, $server->connections());
            $newSocket->stop();
        } finally {
            $oldSocket->stop();
            $server->stop();
        }
    }

    #[Test]
    public function preHandshakeApplicationControlFramesAreBuffered(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);
        $toClient = [];

        foreach ($client->start() as $datagram) {
            $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
        }

        $clientOutputs = [];

        foreach ($toClient as $datagram) {
            $clientOutputs = [...$clientOutputs, ...$client->receiveDatagram($datagram)];
        }

        self::assertTrue($client->isConnected());
        self::assertFalse($server->isConnected());
        $payload = FrameCodec::encode(new NewConnectionIdFrame(1, 0, new ConnectionId('12345678'), \str_repeat("\x11", 16)))
            . FrameCodec::encode(new PathChallengeFrame('abcdefgh'))
            . FrameCodec::encode(new PaddingFrame(64));
        $packet = new ShortPacket($server->localConnectionId(), 7, $payload, 4);
        $wire = PacketCipher::protect($packet, self::clientApplicationSecrets($client)->clientKeys);
        $outgoing = $server->receiveDatagram($wire);
        self::assertSame([], $outgoing);
        self::assertFalse($server->isClosed());

        $serverOutgoing = [];

        foreach ($clientOutputs as $datagram) {
            $serverOutgoing = [...$serverOutgoing, ...$server->receiveDatagram($datagram)];
        }

        $serverOutgoing = [...$serverOutgoing, ...$server->flush()];
        self::assertTrue($server->isConnected());
        $rotation = $server->rotatePeerConnectionId();
        self::assertNotEmpty($rotation);
        $serverFrames = [];
        $serverAppKeys = self::clientApplicationSecrets($client)->serverKeys;

        foreach ($serverOutgoing as $datagram) {
            if ((\ord($datagram[0]) & 0x80) === 0) {
                $serverFrames = [...$serverFrames, ...$this->decodeDatagrams([$datagram], $serverAppKeys, $client->localConnectionId()->length())];
            }
        }

        self::assertContains(
            true,
            \array_map(static fn (Frame $frame): bool => $frame instanceof PathResponseFrame, $serverFrames),
        );
    }

    #[Test]
    public function delegatedOcspResponderMustBeIssuedByCurrentIssuer(): void
    {
        $now = \time() + 5;
        [$rootKey, $rootPem] = self::generateSelfSigned(
            ['commonName' => 'OCSP Root'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [$intermediateKey, $intermediatePem] = self::generateSigned(
            $rootPem,
            $rootKey,
            ['commonName' => 'OCSP Intermediate'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
            10,
        );
        [, $leafPem] = self::generateSigned(
            $intermediatePem,
            $intermediateKey,
            ['commonName' => 'ignored'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:localhost",
            2,
        );
        [$responderKey, $responderPem] = self::generateSigned(
            $rootPem,
            $rootKey,
            ['commonName' => 'Ancestor Responder'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=1.3.6.1.5.5.7.3.9",
            3,
        );
        $intermediateData = CertificateData::fromPem($intermediatePem);
        $leafData = CertificateData::fromPem($leafPem);
        $responderData = CertificateData::fromPem($responderPem);
        $response = self::createOcspResponse(
            $responderKey,
            $intermediateData,
            $leafData,
            $now - 60,
            $now + 3600,
            $responderData,
            X509::derFromPem($responderPem),
        );
        $message = new CertificateMessage([
            new CertificateEntry(X509::derFromPem($leafPem)),
            new CertificateEntry(X509::derFromPem($intermediatePem)),
        ]);

        try {
            CertificateValidator::fromPem($rootPem)->validate($message, 'localhost', $now, 'server', $response);
            self::fail('OCSP responder issued by an ancestor CA must be rejected');
        } catch (QuicException $exception) {
            self::assertStringContainsString('issuer', \strtolower($exception->getMessage()));
        }
    }

    #[Test]
    public function ackHistoryRejectsReplayBelowTrimWatermark(): void
    {
        $ack = new ConnectionAckState();

        for ($index = 0; $index < 300; $index++) {
            self::assertTrue($ack->registerReceived(2, 2, $index * 2));
        }

        self::assertGreaterThan(0, $ack->minimumTracked(2));
        self::assertLessThanOrEqual(256, $ack->trackedRangeCount(2));
        self::assertFalse($ack->registerReceived(2, 2, 0));
        self::assertFalse($ack->registerReceived(2, 2, 10));
        self::assertTrue($ack->registerReceived(2, 2, 601));
    }

    #[Test]
    public function quicClientSupportsConfigurableBindAndInjectedSocket(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $socket = new UdpSocket('127.0.0.1:0');
        $socket->start();
        $client = new QuicClient($socket);
        self::assertSame($socket->getAddress(), $client->getAddress());
        $client->stop();

        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: false);
        $server->start();

        try {
            $client2 = new QuicClient('127.0.0.1:0');
            $client2->connect($server->getAddress(), insecure: true);
            self::assertStringStartsWith('127.0.0.1:', $client2->getAddress());
            $client2->stop();

            try {
                $client6 = new QuicClient('[::1]:0');
                $client6->connect('[::1]:9', insecure: true);
                self::assertStringStartsWith('[::1]:', $client6->getAddress());
                $client6->stop();
            } catch (\Throwable) {
                $this->addToAssertionCount(1);
            }
        } finally {
            $server->stop();
        }
    }

    #[Test]
    public function certificateEntryAndChainLimitsAreEnforced(): void
    {
        $entries = [];

        for ($index = 0; $index < 17; $index++) {
            $entries[] = new CertificateEntry("\x30\x00");
        }

        $encoded = (new CertificateMessage($entries))->encodeBody();

        try {
            CertificateMessage::decodeBody($encoded);
            self::fail('Certificate message with too many entries must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $tooLarge = new CertificateMessage([new CertificateEntry(\str_repeat('a', 65_537))]);

        try {
            CertificateMessage::decodeBody($tooLarge->encodeBody());
            self::fail('Oversized certificate entry must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [, $pem] = self::generateSelfSigned(
            ['commonName' => 'CA'],
            "basicConstraints=CA:TRUE\nkeyUsage=keyCertSign\nsubjectAltName=DNS:limit.example.test",
        );
        $validator = CertificateValidator::fromPem($pem);
        $repeated = new CertificateMessage(\array_fill(0, 17, new CertificateEntry(X509::derFromPem($pem))));

        try {
            $validator->validate($repeated, 'limit.example.test');
            self::fail('Validator must reject oversized certificate messages');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @param list<string> $initial
     */
    private function exchangeQuic(QuicConnection $client, QuicConnection $server, array $initial): void
    {
        $toServer = [...$initial, ...$client->flush()];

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

    private function tlsHandshake(Tls13Client $client, Tls13Server $server): void
    {
        $this->tlsHandshakeWithOutputs($client, $server, false);
    }

    /**
     * @return list<\Renesans\Quic\Tls\HandshakeOutput>
     */
    private function tlsHandshakeWithOutputs(Tls13Client $client, Tls13Server $server, bool $returnOutputs): array
    {
        $outputs = $server->receive($client->start()->encode());

        if ($outputs === []) {
            throw new \RuntimeException('Server produced no handshake output');
        }

        $clientOutputs = [];

        foreach ($outputs as $output) {
            $clientOutputs = [...$clientOutputs, ...$client->receive($output->encode())];
        }

        foreach ($clientOutputs as $output) {
            $server->receive($output->encode());
        }

        return $returnOutputs ? $outputs : [];
    }

    private function waitForEventLoop(callable $condition, float $timeout, bool $allowTimeout = false): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$condition()) {
            if (\hrtime(true) >= $deadline) {
                if ($allowTimeout) {
                    return;
                }

                self::fail('Condition was not satisfied in time');
            }

            self::assertNotNull($this->loop);
            $this->loop->runOnce(Duration::fromMilliseconds(10));
        }
    }

    /**
     * @param list<string> $datagrams
     * @return list<Frame>
     */
    private function decodeDatagrams(array $datagrams, PacketKeys $keys, int $shortDestinationIdLength): array
    {
        $frames = [];

        foreach ($datagrams as $datagram) {
            $opened = PacketCipher::openRaw($datagram, $keys, $shortDestinationIdLength, false);
            $frames = [...$frames, ...FrameCodec::decodeAll($opened['payload'])];
        }

        return $frames;
    }

    private static function cryptoState(QuicConnection $connection): ConnectionCryptoState
    {
        $property = new \ReflectionProperty(QuicConnection::class, 'crypto');
        $crypto = $property->getValue($connection);
        self::assertInstanceOf(ConnectionCryptoState::class, $crypto);

        return $crypto;
    }

    private static function clientTls(QuicConnection $connection): Tls13Client
    {
        $tls = self::cryptoState($connection)->tlsClient();
        self::assertInstanceOf(Tls13Client::class, $tls);

        return $tls;
    }

    private static function tlsServer(QuicConnection $connection): Tls13Server
    {
        $tls = self::cryptoState($connection)->tlsServer();
        self::assertInstanceOf(Tls13Server::class, $tls);

        return $tls;
    }

    private static function clientApplicationSecrets(QuicConnection $connection): \Renesans\Quic\Tls\TrafficSecrets
    {
        $secrets = self::clientTls($connection)->applicationSecrets();
        self::assertInstanceOf(\Renesans\Quic\Tls\TrafficSecrets::class, $secrets);

        return $secrets;
    }

    private static function serverApplicationSecrets(QuicConnection $connection): \Renesans\Quic\Tls\TrafficSecrets
    {
        $secrets = self::tlsServer($connection)->applicationSecrets();
        self::assertInstanceOf(\Renesans\Quic\Tls\TrafficSecrets::class, $secrets);

        return $secrets;
    }

    private static function tpParameter(int $id, string $value): string
    {
        return VarInt::encode($id) . VarInt::encode(\strlen($value)) . $value;
    }

    /**
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateCertificate(): array
    {
        $key = self::newEcKey();
        $csr = @\openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }

    /**
     * @param array<string, string> $dn
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateSelfSigned(array $dn, ?string $extensions = null, int $serial = 1): array
    {
        $key = self::newEcKey();
        $config = self::writeOpenSslConfig($extensions ?? "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature");
        $csr = @\openssl_csr_new($dn, $key, ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'ext']);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $certificate = @\openssl_csr_sign(
            $csr,
            null,
            $key,
            365,
            ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'ext'],
            $serial,
        );
        @\unlink($config);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }

    /**
     * @param array<string, string> $dn
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateSigned(
        string $caPem,
        OpenSSLAsymmetricKey $caKey,
        array $dn,
        string $extensions,
        int $serial = 2,
    ): array {
        $caCertificate = \openssl_x509_read($caPem);
        self::assertInstanceOf(OpenSSLCertificate::class, $caCertificate);
        $config = self::writeOpenSslConfig($extensions);
        $key = self::newEcKey();

        try {
            $csr = @\openssl_csr_new($dn, $key, ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'ext']);
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
            $certificate = @\openssl_csr_sign(
                $csr,
                $caCertificate,
                $caKey,
                365,
                ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'ext'],
                $serial,
            );
            self::assertNotFalse($certificate);
            $pem = '';
            self::assertTrue(\openssl_x509_export($certificate, $pem));

            return [$key, $pem];
        } finally {
            @\unlink($config);
        }
    }

    private static function newEcKey(): OpenSSLAsymmetricKey
    {
        $key = @\openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);

        return $key;
    }

    private static function createRawCertificateWithUriSan(
        CertificateData $issuer,
        OpenSSLAsymmetricKey $issuerKey,
        string $commonName,
        string $uri,
    ): string {
        $leafKey = self::newEcKey();
        $csr = @\openssl_csr_new(['commonName' => $commonName], $leafKey, ['digest_alg' => 'sha256']);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $certificate = @\openssl_csr_sign($csr, null, $leafKey, 30, ['digest_alg' => 'sha256'], 1);
        self::assertNotFalse($certificate);
        $tmpPem = '';
        self::assertTrue(\openssl_x509_export($certificate, $tmpPem));
        $spki = CertificateData::fromPem($tmpPem)->spkiDer;
        $algorithm = self::der(0x30, self::der(0x06, (string) \hex2bin('2a8648ce3d040302')));
        $subject = self::der(
            0x30,
            self::der(0x31, self::der(0x30, self::der(0x06, (string) \hex2bin('550403')) . self::der(0x0C, $commonName))),
        );
        $now = \time();
        $validity = self::der(
            0x30,
            self::der(0x17, \gmdate('ymdHis', $now - 3600) . 'Z')
            . self::der(0x17, \gmdate('ymdHis', $now + 86400) . 'Z'),
        );
        $sanExtension = self::der(
            0x30,
            self::der(0x06, (string) \hex2bin('551d11')) . self::der(0x04, self::der(0x30, self::der(0x86, $uri))),
        );
        $extensions = self::der(0xA3, self::der(0x30, $sanExtension));
        $tbs = self::der(
            0x30,
            self::der(0xA0, self::derInt(2))
            . self::derInt(77777)
            . $algorithm
            . $issuer->subjectDer
            . $validity
            . $subject
            . $spki
            . $extensions,
        );
        $signature = '';
        self::assertTrue(\openssl_sign($tbs, $signature, $issuerKey, 'sha256'));
        $certificateDer = self::der(0x30, $tbs . $algorithm . self::der(0x03, "\x00" . $signature));

        return X509::pemFromDer($certificateDer);
    }

    private static function writeOpenSslConfig(string $extensions): string
    {
        $path = \tempnam(\sys_get_temp_dir(), 'quic-openssl-');
        self::assertIsString($path);
        $content = "[req]\ndistinguished_name=dn\n[dn]\n[ext]\n" . $extensions . "\n";
        self::assertNotFalse(\file_put_contents($path, $content));

        return $path;
    }

    private static function normalizedSerial(CertificateData $certificate): string
    {
        $serial = $certificate->parsed['serialNumberHex'] ?? '';
        $hex = \strtolower(\is_string($serial) ? $serial : '');
        $hex = \ltrim($hex, '0');

        return $hex === '' ? '0' : $hex;
    }

    private static function serialBytes(CertificateData $certificate): string
    {
        $hex = self::normalizedSerial($certificate);
        $hex = \strlen($hex) % 2 === 0 ? $hex : '0' . $hex;
        $bytes = \hex2bin($hex);
        self::assertIsString($bytes);
        $bytes = \ltrim($bytes, "\x00");

        if ($bytes === '') {
            $bytes = "\x00";
        }

        if ((\ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return $bytes;
    }

    private static function der(int $tag, string $value): string
    {
        $length = \strlen($value);

        if ($length < 128) {
            return \chr($tag & 0xFF) . \chr($length) . $value;
        }

        $lengthBytes = \ltrim(\pack('N', $length), "\0");

        return \chr($tag & 0xFF) . \chr((0x80 | \strlen($lengthBytes)) & 0xFF) . $lengthBytes . $value;
    }

    private static function derInt(int $value): string
    {
        $bytes = '';

        do {
            $bytes = \chr($value & 0xFF) . $bytes;
            $value >>= 8;
        } while ($value > 0);

        if ((\ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return self::der(0x02, $bytes);
    }

    private static function generalizedTime(int $timestamp): string
    {
        return self::der(0x18, \gmdate('YmdHis', $timestamp) . 'Z');
    }

    /**
     * @param list<string> $revokedSerialsHex
     */
    private static function createCrl(
        OpenSSLAsymmetricKey $signerKey,
        CertificateData $issuer,
        array $revokedSerialsHex,
        int $thisUpdate,
        ?int $nextUpdate,
        int $crlNumber,
    ): string {
        $algorithm = self::der(0x30, self::der(0x06, (string) \hex2bin('2a8648ce3d040302')));
        $tbsContent = self::derInt(1)
            . $algorithm
            . $issuer->subjectDer
            . self::generalizedTime($thisUpdate);

        if ($nextUpdate !== null) {
            $tbsContent .= self::generalizedTime($nextUpdate);
        }

        if ($revokedSerialsHex !== []) {
            $revoked = '';

            foreach ($revokedSerialsHex as $serialHex) {
                $hex = \strlen($serialHex) % 2 === 0 ? $serialHex : '0' . $serialHex;
                $serialBytes = \hex2bin($hex);
                self::assertIsString($serialBytes);
                $serialBytes = \ltrim($serialBytes, "\x00");

                if ($serialBytes === '') {
                    $serialBytes = "\x00";
                }

                if ((\ord($serialBytes[0]) & 0x80) !== 0) {
                    $serialBytes = "\x00" . $serialBytes;
                }

                $revoked .= self::der(0x30, self::der(0x02, $serialBytes) . self::generalizedTime($thisUpdate));
            }

            $tbsContent .= self::der(0x30, $revoked);
        }

        $crlNumberExtension = self::der(
            0x30,
            self::der(0x06, (string) \hex2bin('551d14')) . self::der(0x04, self::derInt($crlNumber)),
        );
        $tbsContent .= self::der(0xA0, self::der(0x30, $crlNumberExtension));
        $tbs = self::der(0x30, $tbsContent);
        $signature = '';
        self::assertTrue(\openssl_sign($tbs, $signature, $signerKey, 'sha256'));
        $crlDer = self::der(0x30, $tbs . $algorithm . self::der(0x03, "\x00" . $signature));

        return "-----BEGIN X509 CRL-----\n"
            . \chunk_split(\base64_encode($crlDer), 64, "\n")
            . "-----END X509 CRL-----\n";
    }

    private static function connectionCount(QuicServer $server): int
    {
        return \count($server->connections());
    }

    private static function createOcspResponse(
        OpenSSLAsymmetricKey $signerKey,
        CertificateData $issuer,
        CertificateData $leaf,
        int $producedAt,
        int $nextUpdate,
        CertificateData $responder,
        string $responderDer,
    ): string {
        $sha1Algorithm = self::der(
            0x30,
            self::der(0x06, (string) \hex2bin('2b0e03021a')) . self::der(0x05, ''),
        );
        $certId = self::der(
            0x30,
            $sha1Algorithm
            . self::der(0x04, \sha1($issuer->subjectDer, true))
            . self::der(0x04, \sha1($issuer->publicKeyBits, true))
            . self::der(0x02, self::serialBytes($leaf)),
        );
        $single = self::der(
            0x30,
            $certId
            . self::der(0x80, '')
            . self::generalizedTime($producedAt)
            . self::der(0xA0, self::generalizedTime($nextUpdate)),
        );
        $tbs = self::der(
            0x30,
            self::der(0xA1, $responder->subjectDer)
            . self::generalizedTime($producedAt)
            . self::der(0x30, $single),
        );
        $algorithm = self::der(0x30, self::der(0x06, (string) \hex2bin('2a8648ce3d040302')));
        $signature = '';
        self::assertTrue(\openssl_sign($tbs, $signature, $signerKey, 'sha256'));
        $basic = $tbs
            . $algorithm
            . self::der(0x03, "\x00" . $signature)
            . self::der(0xA0, self::der(0x30, $responderDer));
        $basicResponse = self::der(0x30, $basic);
        $responseBytes = self::der(
            0x30,
            self::der(0x06, (string) \hex2bin('2b0601050507300101')) . self::der(0x04, $basicResponse),
        );

        return self::der(0x30, self::der(0x0A, "\0") . self::der(0xA0, $responseBytes));
    }
}
