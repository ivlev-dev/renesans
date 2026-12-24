<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Frame;
use Renesans\Quic\Http3\Http3FrameCodec;
use Renesans\Quic\Http3\Http3FrameParser;
use Renesans\Quic\Http3\Http3FrameType;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\Http3\Http3Response;
use Renesans\Quic\Http3\Http3Setting;
use Renesans\Quic\Http3\Http3Settings;
use Renesans\Quic\Http3\QPack;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\Tls\CertificateVerify;

final class Http3Test extends TestCase
{
    #[Test]
    public function encodesAndDecodesFramesSettingsAndIncrementalParser(): void
    {
        $settings = [
            Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_ENABLED => 1,
            Http3Setting::WT_INITIAL_MAX_DATA => 1_048_576,
        ];
        $settingsFrame = new Http3Frame(Http3FrameType::SETTINGS, Http3Settings::encode($settings));
        $wire = Http3FrameCodec::encode($settingsFrame);
        $decodedSettings = Http3Settings::decode(Http3FrameCodec::decode($wire)->payload);
        \ksort($settings, \SORT_NUMERIC);
        \ksort($decodedSettings, \SORT_NUMERIC);
        self::assertSame($settings, $decodedSettings);

        $headersFrame = Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, QPack::encode([
            [':method', 'GET'],
            [':path', '/hello'],
            [':authority', 'localhost'],
            [':scheme', 'https'],
        ]));
        $dataFrame = Http3FrameCodec::encodeFrame(Http3FrameType::DATA, 'body');
        $parser = new Http3FrameParser();
        $frames = [];

        foreach (\str_split($wire . $headersFrame . $dataFrame, 3) as $chunk) {
            $frames = [...$frames, ...$parser->push($chunk)];
        }

        self::assertCount(3, $frames);
        self::assertSame(Http3FrameType::SETTINGS, $frames[0]->type);
        self::assertSame(Http3FrameType::HEADERS, $frames[1]->type);
        self::assertSame(Http3FrameType::DATA, $frames[2]->type);
        self::assertSame('body', $frames[2]->payload);
        self::assertSame(0, $parser->bufferedBytes());
    }

    #[Test]
    public function qpackEncodesLiteralsAndDecodesStaticIndexedFields(): void
    {
        $headers = [
            [':method', 'POST'],
            [':path', '/items/' . \str_repeat('x', 130)],
            ['x-custom', 'value'],
        ];
        self::assertSame($headers, QPack::decode(QPack::encode($headers)));

        // Prefix 0/0, static indexed :method GET (index 17).
        self::assertSame([[':method', 'GET']], QPack::decode("\x00\x00\xd1"));
        // Literal with static name reference :path (index 1) and value "/x".
        self::assertSame([[':path', '/x']], QPack::decode("\x00\x00\x51\x02/x"));

        foreach (["", "\x00", "\x01\x00", "\x00\x00\xff"] as $invalid) {
            try {
                QPack::decode($invalid);
                self::fail('Invalid QPACK block must fail');
            } catch (Http3Exception) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function performsPlainHttp3RequestAndResponse(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $seenRequest = null;
        $seenResponse = null;

        $server->onRequest(static function (Http3Request $request) use ($server, &$seenRequest): void {
            $seenRequest = $request;
            $server->respond($request->streamId, 200, ['content-type' => 'text/plain', 'x-test' => 'yes'], 'pong');
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        self::assertTrue($client->isReady());
        self::assertTrue($server->isReady());

        $streamId = $client->request(
            'GET',
            '/ping?x=1',
            ['x-client' => '1'],
            '',
            true,
            null,
            static function (Http3Response $response) use (&$seenResponse): void {
                $seenResponse = $response;
            },
            'example.test',
        );
        $this->pump($clientQuic, $serverQuic);

        self::assertNotNull($seenRequest);
        self::assertSame($streamId, $seenRequest->streamId);
        self::assertSame('GET', $seenRequest->method);
        self::assertSame('/ping?x=1', $seenRequest->path);
        self::assertSame('example.test', $seenRequest->authority);
        self::assertSame('1', $seenRequest->header('x-client'));
        self::assertSame('', $seenRequest->body);

        self::assertNotNull($seenResponse);
        self::assertSame(200, $seenResponse->status);
        self::assertSame('pong', $seenResponse->body);
        self::assertSame('yes', $seenResponse->header('x-test'));
        self::assertTrue($seenResponse->finished);
    }

    /**
     * @param list<string> $initial
     */
    private function pump(QuicConnection $client, QuicConnection $server, array $initial = []): void
    {
        $toServer = [...$initial, ...$client->flush()];
        $toClient = $server->flush();

        for ($round = 0; $round < 100; $round++) {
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
        $certificate = @\openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
