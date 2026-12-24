<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Push;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\Http3\Http3Response;
use Renesans\Quic\QuicConnection;

final class Http3ServerPushTest extends TestCase
{
    #[Test]
    public function serverPushPromiseAndPushStreamReachClientOverQuic(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverPushId = null;
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverPushId): void {
            $serverPushId = $server->pushPromise(
                $request->streamId,
                'GET',
                '/asset.css',
                ['accept' => 'text/css', 'x-push-req' => '1'],
                'body { color: red; }',
                true,
                200,
                ['content-type' => 'text/css', 'x-push-resp' => 'yes'],
                'example.test',
            );
            $server->respond($request->streamId, 200, [], 'main');
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());

        $promises = [];
        $pushes = [];
        $client->onPushPromise(static function (Http3Push $push) use (&$promises): void {
            $promises[] = $push;
        });
        $client->onPush(static function (Http3Push $push) use (&$pushes): void {
            $pushes[] = $push;
        });

        $response = null;
        $streamId = $client->request(
            'GET',
            '/index.html',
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

        self::assertSame(0, $serverPushId);
        self::assertSame(1, $server->nextPushId());
        self::assertInstanceOf(Http3Response::class, $response);
        self::assertSame('main', $response->body);
        self::assertSame($streamId, $server->push(0)?->requestStreamId);

        self::assertCount(1, $promises);
        self::assertCount(1, $pushes);
        $push = $client->push(0);
        self::assertInstanceOf(Http3Push::class, $push);
        self::assertSame($push, $promises[0]);
        self::assertSame($push, $pushes[0]);
        self::assertTrue($push->promiseReceived);
        self::assertTrue($push->headersReceived);
        self::assertTrue($push->finished);
        self::assertSame('GET', $push->method);
        self::assertSame('/asset.css', $push->path);
        self::assertSame('example.test', $push->authority);
        self::assertSame('https', $push->scheme);
        self::assertSame('text/css', $push->requestHeader('accept'));
        self::assertSame('1', $push->requestHeader('x-push-req'));
        self::assertSame(200, $push->status);
        self::assertSame('text/css', $push->header('content-type'));
        self::assertSame('yes', $push->responseHeader('x-push-resp'));
        self::assertSame('body { color: red; }', $push->body);
        self::assertNotNull($push->streamId);
        self::assertSame(1, $client->nextPushId());
        self::assertCount(1, $client->pushes());
    }

    #[Test]
    public function clientAndServerEnforcePushPreconditions(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());

        try {
            $client->pushPromise(0, 'GET', '/asset');
            self::fail('Client must not send PUSH_PROMISE');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $server->pushPromise(1, 'GET', '/asset');
            self::fail('Server must reject server-initiated request stream IDs');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $server->pushPromise(0, 'GET', '/asset');
            self::fail('Server must reject push for an unknown request stream');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $server->onRequest(static function (Http3Request $request) use ($server): void {
            $server->respond($request->streamId, 200, [], 'ok');
        });
        $client->request('GET', '/first', [], '', true, null, null, 'example.test');
        $this->pump($clientQuic, $serverQuic);

        $server->goAway(0);

        try {
            $server->pushPromise(0, 'GET', '/asset');
            self::fail('Server must reject push after GOAWAY');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function cancelPushSendsCancelPushFrameAndAbortsServerPush(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $server->onRequest(static function (Http3Request $request) use ($server): void {
            $server->pushPromise($request->streamId, 'GET', '/asset.js', [], 'console.log(1)');
            $server->respond($request->streamId, 200, [], 'ok');
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $client->request('GET', '/', [], '', true, null, null, 'example.test');
        $this->pump($clientQuic, $serverQuic);

        self::assertNotNull($client->push(0));
        self::assertFalse($client->push(0)->cancelled);

        $client->cancelPush(0);
        self::assertTrue($client->push(0)?->cancelled);
        $this->pump($clientQuic, $serverQuic);

        $serverPush = $server->push(0);
        self::assertNotNull($serverPush);
        self::assertTrue($serverPush->cancelled);
        self::assertSame(0x010C, $serverPush->cancelErrorCode);

        try {
            $client->cancelPush(999);
            self::fail('Cancel push beyond MAX_PUSH_ID must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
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
