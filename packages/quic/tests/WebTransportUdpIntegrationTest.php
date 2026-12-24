<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\QuicClient;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicServer;
use Renesans\Quic\WebTransport\WebTransportSession;
use Renesans\Quic\WebTransport\WebTransportStream;
use Time\Duration;

final class WebTransportUdpIntegrationTest extends TestCase
{
    private EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    #[Test]
    public function exchangesWebTransportStreamAndDatagramOverUdp(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $quicServer = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey);
        $serverHttp3 = null;
        $serverSession = null;

        $quicServer->onConnection(static function (QuicConnection $connection) use (&$serverHttp3, &$serverSession): void {
            $http3 = new Http3Connection($connection, true);
            $serverHttp3 = $http3;
            $http3->onRequest(static function (Http3Request $request) use ($http3, &$serverSession): void {
                $session = $http3->acceptWebTransport($request);
                $serverSession = $session;
                $session->onStream(static function (WebTransportStream $stream): void {
                    $stream->onData(static function (string $data, bool $fin) use ($stream): void {
                        if ($stream->canWrite()) {
                            $stream->write('echo:' . $data, $fin);
                        }
                    });
                });
                $session->onDatagram(static function (string $data) use ($session): void {
                    $session->sendDatagram('echo-dg:' . $data);
                });
            });
        });
        $quicServer->start();
        $client = new QuicClient();

        try {
            $connection = $client->connect($quicServer->getAddress(), insecure: true);
            $clientHttp3 = new Http3Connection($connection, false);

            $this->waitFor(static function () use ($clientHttp3, &$serverHttp3): bool {
                return $clientHttp3->isReady() && $serverHttp3 !== null && $serverHttp3->isReady();
            }, 2.0);

            $session = $clientHttp3->openWebTransportSession('localhost', '/wt');
            $client->flush();

            $this->waitFor(static function () use ($session, &$serverSession): bool {
                return $session->isEstablished()
                    && $serverSession instanceof WebTransportSession
                    && $serverSession->isEstablished();
            }, 2.0);

            $clientData = [];
            $stream = $session->openBidirectionalStream();
            $stream->onData(static function (string $data, bool $fin) use (&$clientData): void {
                $clientData[] = [$data, $fin];
            });
            $stream->write('hello-wt-udp', true);
            $client->flush();

            $this->waitFor(static function () use (&$clientData, $stream): bool {
                return $clientData !== [] && $stream->isRemoteFinished();
            }, 2.0);
            self::assertSame([['echo:hello-wt-udp', true]], $clientData);

            $datagrams = [];
            $session->onDatagram(static function (string $data) use (&$datagrams): void {
                $datagrams[] = $data;
            });
            $session->sendDatagram('ping-udp');
            $client->flush();

            $this->waitFor(static function () use (&$datagrams): bool {
                return $datagrams !== [];
            }, 2.0);
            self::assertSame(['echo-dg:ping-udp'], $datagrams);
        } finally {
            $client->stop();
            $quicServer->stop();
        }
    }

    private function waitFor(callable $condition, float $timeout): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$condition()) {
            if (\hrtime(true) >= $deadline) {
                self::fail('Condition was not satisfied in time');
            }

            $this->loop->runOnce(Duration::fromMilliseconds(10));
        }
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
