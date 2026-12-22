<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Priority;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\Http3\Http3Response;
use Renesans\Quic\QuicConnection;

final class Http3PriorityTest extends TestCase
{
    #[Test]
    public function parsesAndSerializesRfc9218PriorityHeader(): void
    {
        $default = Http3Priority::parseHeader(null);
        self::assertSame(3, $default->urgency);
        self::assertFalse($default->incremental);
        self::assertSame('u=3', $default->toHeader());
        self::assertSame(['urgency' => 3, 'incremental' => false], $default->toArray());

        $parsed = Http3Priority::parse('u=0, i');
        self::assertSame(0, $parsed->urgency);
        self::assertTrue($parsed->incremental);
        self::assertSame('u=0, i', $parsed->toHeader());
        self::assertSame($parsed->toHeader(), Http3Priority::parse($parsed->toHeader())->toHeader());

        $incrementalFalse = Http3Priority::parse('i=?0, u=7;foo=bar, unknown="x,y"');
        self::assertSame(7, $incrementalFalse->urgency);
        self::assertFalse($incrementalFalse->incremental);

        $trueBoolean = Http3Priority::parse('i=?1');
        self::assertTrue($trueBoolean->incremental);

        $empty = Http3Priority::parse('   ');
        self::assertSame(3, $empty->urgency);
        self::assertFalse($empty->incremental);

        foreach (['u=8', 'u=-1', 'u=abc', 'u', 'i=yes', '=1', 'u=1, "unterminated'] as $invalid) {
            try {
                Http3Priority::parse($invalid);
                self::fail('Invalid priority header must be rejected: ' . $invalid);
            } catch (Http3Exception) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function storesStreamPrioritiesAndOrdersQueuedWrites(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client();
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverRequests = [];
        $serverPriorities = [];
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverRequests, &$serverPriorities): void {
            $serverRequests[$request->streamId] = $request;
            $serverPriorities[$request->streamId] = $server->streamPriority($request->streamId);
            $server->respond(
                $request->streamId,
                200,
                ['priority' => 'u=5'],
                'ok-' . $request->path,
            );
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());

        self::assertSame(['urgency' => 3, 'incremental' => false], $client->streamPriority(0));

        $streamA = $client->request('GET', '/a', ['priority' => 'u=7'], '', true, null, null, 'example.test', true, true);
        $streamB = $client->request('GET', '/b', ['priority' => 'u=0, i'], '', true, null, null, 'example.test', true, true);
        $streamC = $client->request('GET', '/c', ['priority' => 'u=0'], '', true, null, null, 'example.test', true, true);
        $streamD = $client->request('GET', '/d', [], '', true, null, null, 'example.test', true, true);

        self::assertSame(['urgency' => 7, 'incremental' => false], $client->streamPriority($streamA));
        self::assertSame(['urgency' => 0, 'incremental' => true], $client->streamPriority($streamB));
        self::assertSame(['urgency' => 0, 'incremental' => false], $client->streamPriority($streamC));
        self::assertSame(['urgency' => 3, 'incremental' => false], $client->streamPriority($streamD));
        self::assertSame([$streamC, $streamB, $streamD, $streamA], $client->pendingWriteStreamIds());

        $client->setStreamPriority($streamD, 0, false);
        self::assertSame(['urgency' => 0, 'incremental' => false], $client->streamPriority($streamD));
        self::assertSame([$streamC, $streamD, $streamB, $streamA], $client->pendingWriteStreamIds());

        $datagrams = $client->flush();
        $this->pump($clientQuic, $serverQuic, $datagrams);

        self::assertCount(4, $serverRequests);
        self::assertSame(7, $serverRequests[$streamA]->priority?->urgency);
        self::assertSame(0, $serverRequests[$streamB]->priority?->urgency);
        self::assertTrue($serverRequests[$streamB]->priority?->incremental);
        self::assertSame(['urgency' => 0, 'incremental' => true], $serverPriorities[$streamB]);
        self::assertSame(['urgency' => 3, 'incremental' => false], $serverPriorities[$streamD]);

        $responses = [];
        $fresh = $client->request(
            'GET',
            '/fresh',
            ['priority' => 'u=1, i'],
            '',
            true,
            null,
            static function (Http3Response $response) use (&$responses): void {
                $responses[] = $response;
            },
            'example.test',
        );
        $this->pump($clientQuic, $serverQuic);
        self::assertCount(1, $responses);
        self::assertSame(5, $responses[0]->priority?->urgency);
        self::assertFalse($responses[0]->priority?->incremental ?? true);
        self::assertSame(['urgency' => 5, 'incremental' => false], $client->streamPriority($fresh));
        self::assertSame(['urgency' => 1, 'incremental' => true], $serverPriorities[$fresh]);

        try {
            $client->setStreamPriority(-1, 0);
            self::fail('Negative stream ID must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $client->setStreamPriority($streamA, 8);
            self::fail('Urgency above 7 must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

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
        self::assertNotFalse($csr);
        $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
