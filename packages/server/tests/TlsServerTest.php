<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Server\Connection;
use Renesans\Server\Exception\ServerException;
use Renesans\Server\ServerOptions;
use Renesans\Server\Tests\Support\TlsTestHelper;
use Renesans\Server\TlsOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/ServerTestCase.php';
require_once __DIR__ . '/Support/TlsTestHelper.php';

final class TlsServerTest extends ServerTestCase
{
    private TlsTestHelper $tls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tls = new TlsTestHelper();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->tls->cleanup();
    }

    #[Test]
    public function missingCertificateFilesThrowServerException(): void
    {
        $server = $this->createServer(
            '127.0.0.1:0',
            new ServerOptions(tls: new TlsOptions('/nonexistent/cert.pem')),
        );

        try {
            $server->start();
            $this->fail('Expected ServerException');
        } catch (ServerException $error) {
            $this->assertStringContainsString('certificate', \strtolower($error->getMessage()));
        }

        $cert = $this->tls->createCertificate();
        $server = $this->createServer(
            '127.0.0.1:0',
            new ServerOptions(tls: new TlsOptions($cert['cert'], $cert['key'] . '.missing')),
        );

        try {
            $server->start();
            $this->fail('Expected ServerException');
        } catch (ServerException $error) {
            $this->assertStringContainsString('key', \strtolower($error->getMessage()));
        }
    }

    #[Test]
    public function handshakeNegotiatesAlpnAndEchoesOverTls(): void
    {
        $cert = $this->tls->createCertificate();
        $captured = [];
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(
            tls: new TlsOptions(
                localCert: $cert['cert'],
                localKey: $cert['key'],
                alpnProtocols: ['h2', 'http/1.1'],
            ),
        ));
        $server->onConnection(static function (Connection $connection) use (&$captured): void {
            $captured[] = [
                'tls' => $connection->isTls(),
                'protocol' => $connection->getTlsProtocol(),
                'alpn' => $connection->getTlsAlpnProtocol(),
                'cipher' => $connection->getTlsCipher(),
            ];
            $data = $connection->read();

            if ($data !== '') {
                $connection->write('echo:' . $data);
            }
        });
        $server->start();

        $driver = async(function () use ($server): array {
            $results = [];

            foreach (['h2', 'http/1.1'] as $alpn) {
                $client = TlsTestHelper::connectTls($server->getAddress(), $alpn);
                $this->clientWriteAll($client, 'hello');
                $results[$alpn] = $this->clientReadExactly($client, 10);
                \fclose($client);
            }

            $noAlpnClient = TlsTestHelper::connectTls($server->getAddress());
            $this->clientWriteAll($noAlpnClient, 'plain');
            $results['none'] = $this->clientReadExactly($noAlpnClient, 10);
            \fclose($noAlpnClient);
            delay(0.01);
            $server->stop(0.5);

            return $results;
        });

        $results = $this->awaitFuture($driver);

        $this->assertSame('echo:hello', $results['h2']);
        $this->assertSame('echo:hello', $results['http/1.1']);
        $this->assertSame('echo:plain', $results['none']);
        $this->assertCount(3, $captured);
        $this->assertTrue($captured[0]['tls']);
        $this->assertSame('h2', $captured[0]['alpn']);
        $this->assertNotNull($captured[0]['protocol']);
        $this->assertNotNull($captured[0]['cipher']);
        $this->assertSame('http/1.1', $captured[1]['alpn']);
        $this->assertNull($captured[2]['alpn']);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function combinedCertificateAndKeyFileWorks(): void
    {
        $cert = $this->tls->createCertificate();
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(
            tls: new TlsOptions(localCert: $cert['combined']),
        ));
        $server->onConnection(static function (Connection $connection): void {
            $connection->write($connection->read());
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $client = TlsTestHelper::connectTls($server->getAddress(), 'http/1.1');
            $this->clientWriteAll($client, 'combined');
            $reply = $this->clientReadExactly($client, 8);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $reply;
        });

        $this->assertSame('combined', $this->awaitFuture($driver));
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function untrustedCertificateIsRejectedByClientAndServerKeepsRunning(): void
    {
        $cert = $this->tls->createCertificate();
        $other = $this->tls->createCertificate('other');
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(
            tls: new TlsOptions($cert['cert'], $cert['key'], alpnProtocols: ['http/1.1']),
        ));
        $connections = 0;
        $server->onConnection(static function (Connection $connection) use (&$connections): void {
            $connections++;
            $connection->write($connection->read());
        });
        $server->start();

        $driver = async(function () use ($server, $other): array {
            $context = \stream_context_create(['ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => false,
                'allow_self_signed' => false,
                'cafile' => $other['cert'],
            ]]);
            $errno = 0;
            $errstr = '';
            $bad = @\stream_socket_client(
                'tcp://' . $server->getAddress(),
                $errno,
                $errstr,
                1.0,
                \STREAM_CLIENT_CONNECT,
                $context,
            );
            $this->assertIsResource($bad);
            \stream_set_blocking($bad, false);
            $verified = TlsTestHelper::enableClientCrypto($bad, 1.0);
            @\fclose($bad);

            $good = TlsTestHelper::connectTls($server->getAddress(), 'http/1.1');
            $this->clientWriteAll($good, 'still-alive');
            $reply = $this->clientReadExactly($good, 11);
            \fclose($good);
            delay(0.01);
            $server->stop(0.5);

            return [$verified, $reply];
        });

        [$verified, $reply] = $this->awaitFuture($driver);

        $this->assertFalse($verified);
        $this->assertSame('still-alive', $reply);
        $this->assertSame(1, $connections);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function abortedHandshakeDoesNotInvokeHandlerOrBreakServer(): void
    {
        $cert = $this->tls->createCertificate();
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(
            tls: new TlsOptions($cert['cert'], $cert['key']),
        ));
        $received = [];
        $server->onConnection(static function (Connection $connection) use (&$received): void {
            $data = $connection->read();
            $received[] = $data;
            $connection->write($data);
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $raw = $this->connect($server->getAddress());
            $this->clientWriteAll($raw, 'not a tls handshake');
            delay(0.02);
            \fclose($raw);
            delay(0.02);

            $client = TlsTestHelper::connectTls($server->getAddress());
            $this->clientWriteAll($client, 'ok');
            $reply = $this->clientReadExactly($client, 2);
            \fclose($client);
            delay(0.01);
            $server->stop(0.5);

            return $reply;
        });

        $this->assertSame('ok', $this->awaitFuture($driver));
        $this->assertSame(['ok'], $received);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function handshakeTimeoutClosesIdleClient(): void
    {
        $cert = $this->tls->createCertificate();
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(
            tls: new TlsOptions(
                localCert: $cert['cert'],
                localKey: $cert['key'],
                handshakeTimeout: 0.05,
            ),
        ));
        $called = false;
        $server->onConnection(static function () use (&$called): void {
            $called = true;
        });
        $server->start();

        $driver = async(function () use ($server): string {
            $raw = $this->connect($server->getAddress());
            delay(0.12);
            $remaining = $this->clientReadAll($raw);

            return $remaining;
        });
        $this->assertSame('', $this->awaitFuture($driver, 1.0));
        $this->assertFalse($called);

        $server->stop(0.5);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function stopDuringHandshakeClosesPendingConnection(): void
    {
        $cert = $this->tls->createCertificate();
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(
            tls: new TlsOptions($cert['cert'], $cert['key'], handshakeTimeout: 5.0),
        ));
        $called = false;
        $server->onConnection(static function () use (&$called): void {
            $called = true;
        });
        $server->start();

        $raw = $this->connect($server->getAddress());
        $this->clientWriteAll($raw, "\x16\x03\x01\x00");
        $driver = async(function () use ($server): void {
            delay(0.02);
            $server->stop(0.5);
        });
        $this->awaitFuture($driver);

        $this->assertFalse($server->isRunning());
        $this->assertSame(0, $server->getConnectionCount());
        $this->assertFalse($called);
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function plainTcpStillWorksAlongsideTlsConfiguration(): void
    {
        $cert = $this->tls->createCertificate();
        $tlsServer = $this->createServer('127.0.0.1:0', new ServerOptions(
            tls: new TlsOptions($cert['cert'], $cert['key']),
        ));
        $tlsServer->onConnection(static function (Connection $connection): void {
            $connection->write($connection->isTls() ? 'tls' : 'plain');
        });
        $tlsServer->start();

        $plainServer = $this->createServer();
        $plainServer->onConnection(static function (Connection $connection): void {
            $connection->write($connection->isTls() ? 'tls' : 'plain');
        });
        $plainServer->start();

        $driver = async(function () use ($plainServer, $tlsServer): array {
            $plain = $this->connect($plainServer->getAddress());
            $plainReply = $this->clientReadExactly($plain, 5);
            \fclose($plain);

            $tls = TlsTestHelper::connectTls($tlsServer->getAddress());
            $tlsReply = $this->clientReadExactly($tls, 3);
            \fclose($tls);

            delay(0.01);
            $plainServer->stop(0.5);
            $tlsServer->stop(0.5);

            return [$plainReply, $tlsReply];
        });

        $this->assertSame(['plain', 'tls'], $this->awaitFuture($driver));
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function reloadTlsCertificatesAffectsNewConnectionsOnly(): void
    {
        $first = $this->tls->createCertificate('one');
        $second = $this->tls->createCertificate('two');
        $server = $this->createServer('127.0.0.1:0', new ServerOptions(
            tls: new TlsOptions(localCert: $first['cert'], localKey: $first['key']),
        ));
        $server->onConnection(static function (Connection $connection): void {
            while (true) {
                $data = $connection->read();

                if ($data === '') {
                    break;
                }

                $connection->write('echo:' . $data);
            }
        });
        $server->start();

        $driver = async(function () use ($server, $second): array {
            $existing = TlsTestHelper::connectTls($server->getAddress());
            $this->clientWriteAll($existing, 'before');
            $before = $this->clientReadExactly($existing, 11);

            $server->reloadTlsCertificates(new TlsOptions(
                localCert: $second['cert'],
                localKey: $second['key'],
            ));

            $this->clientWriteAll($existing, 'after');
            $after = $this->clientReadExactly($existing, 10);
            \fclose($existing);

            $newCn = '';
            $fresh = $this->connectTlsWithCertificate($server->getAddress(), $newCn);
            $this->clientWriteAll($fresh, 'fresh');
            $freshReply = $this->clientReadExactly($fresh, 10);
            \fclose($fresh);

            $failed = false;

            try {
                $server->reloadTlsCertificates(new TlsOptions(localCert: '/nonexistent/cert.pem'));
            } catch (ServerException) {
                $failed = true;
            }

            $stillCn = '';
            $still = $this->connectTlsWithCertificate($server->getAddress(), $stillCn);
            \fclose($still);

            delay(0.01);
            $server->stop(0.5);

            return [$before, $after, $newCn, $freshReply, $failed, $stillCn];
        });

        [$before, $after, $newCn, $freshReply, $failed, $stillCn] = $this->awaitFuture($driver);

        $this->assertSame('echo:before', $before);
        $this->assertSame('echo:after', $after);
        $this->assertSame('two', $newCn);
        $this->assertSame('echo:fresh', $freshReply);
        $this->assertTrue($failed);
        $this->assertSame('two', $stillCn);
        $this->assertTrue($this->loop->isIdle());
    }

    /**
     * @return resource
     */
    private function connectTlsWithCertificate(string $address, string &$commonName): mixed
    {
        $context = \stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
                'capture_peer_cert' => true,
            ],
        ]);
        $errno = 0;
        $errstr = '';
        $stream = @\stream_socket_client(
            'tcp://' . $address,
            $errno,
            $errstr,
            1.0,
            \STREAM_CLIENT_CONNECT,
            $context,
        );

        $this->assertIsResource($stream, \sprintf('TLS connect failed: [%d] %s', $errno, $errstr));
        \stream_set_blocking($stream, false);
        $this->assertTrue(TlsTestHelper::enableClientCrypto($stream));
        $params = \stream_context_get_params($stream);
        $certificate = $params['options']['ssl']['peer_certificate'] ?? null;
        $parsed = $certificate instanceof \OpenSSLCertificate ? \openssl_x509_parse($certificate) : false;
        $subject = \is_array($parsed) && \is_array($parsed['subject'] ?? null) ? $parsed['subject'] : [];
        $commonName = \is_string($subject['CN'] ?? null) ? $subject['CN'] : '';

        return $stream;
    }
}
