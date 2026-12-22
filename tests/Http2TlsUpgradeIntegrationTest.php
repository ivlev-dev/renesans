<?php

declare(strict_types=1);

namespace Renesans\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\StreamingBody;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;
use Time\Duration;

use function Renesans\Coroutine\async;

final class Http2TlsUpgradeIntegrationTest extends TestCase
{
    private EventLoop $loop;

    /** @var list<HttpServer> */
    private array $servers = [];

    /** @var list<HttpClient> */
    private array $clients = [];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->clients = [];

        foreach ($this->servers as $server) {
            try {
                $server->stop(0.0);
            } catch (\Throwable) {
            }
        }

        $this->servers = [];

        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        $this->tempFiles = [];
        Loop::reset();
    }

    /**
     * @return array{cert: string, key: string}
     */
    private function createCertificate(): array
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);

        if ($key === false) {
            self::fail('Failed to generate private key');
        }

        $csr = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);

        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            self::fail('Failed to generate CSR');
        }

        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);

        if ($certificate === false) {
            self::fail('Failed to sign certificate');
        }

        $certPem = '';
        $keyPem = '';

        if (!openssl_x509_export($certificate, $certPem) || !openssl_pkey_export($key, $keyPem)) {
            self::fail('Failed to export certificate or key');
        }

        $base = sys_get_temp_dir() . '/renesans-tls-it-' . bin2hex(random_bytes(8));
        $certFile = $base . '.crt';
        $keyFile = $base . '.key';

        if (file_put_contents($certFile, $certPem) === false || file_put_contents($keyFile, $keyPem) === false) {
            self::fail('Failed to write certificate files');
        }

        $this->tempFiles[] = $certFile;
        $this->tempFiles[] = $keyFile;

        return ['cert' => $certFile, 'key' => $keyFile];
    }

    /**
     * @param list<string> $alpnProtocols
     */
    private function startTlsServer(array $alpnProtocols, ?HttpServerOptions $options = null): HttpServer
    {
        $cert = $this->createCertificate();
        $server = new HttpServer(
            '127.0.0.1:0',
            new ServerOptions(tls: new TlsOptions(
                localCert: $cert['cert'],
                localKey: $cert['key'],
                alpnProtocols: $alpnProtocols,
            )),
            $this->loop,
            $options,
        );
        $server->start();
        $this->servers[] = $server;

        return $server;
    }

    private function startPlainServer(?HttpServerOptions $options = null): HttpServer
    {
        $server = new HttpServer('127.0.0.1:0', null, $this->loop, $options);
        $server->start();
        $this->servers[] = $server;

        return $server;
    }

    private function createClient(?HttpClientOptions $options = null): HttpClient
    {
        $client = new HttpClient($options, $this->loop);
        $this->clients[] = $client;

        return $client;
    }

    private function runCoroutine(callable $callback, float $timeout = 10.0): mixed
    {
        $future = async($callback);
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Coroutine did not complete in time');
            }

            $remaining = min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        return $future->await();
    }

    private function httpsUrl(HttpServer $server): string
    {
        return 'https://' . $server->getHost() . ':' . $server->getPort();
    }

    private function insecureTlsClientOptions(bool $http2 = true): HttpClientOptions
    {
        return new HttpClientOptions(
            connectTimeout: 2.0,
            requestTimeout: 5.0,
            verifyPeer: false,
            verifyPeerName: false,
            allowSelfSigned: true,
            http2: $http2,
        );
    }

    #[Test]
    public function httpsAlpnNegotiatesHttp2AndStreamsBodies(): void
    {
        $server = $this->startTlsServer(['h2', 'http/1.1']);
        $received = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$received): ResponseInterface {
            $body = $request->getBody();
            $content = '';

            while (true) {
                $chunk = $body->read(4096);

                if ($chunk === '') {
                    break;
                }

                $content .= $chunk;
            }

            $received['length'] = strlen($content);
            $received['protocol'] = $request->getProtocolVersion();

            return new Response(
                200,
                ['Content-Type' => 'application/octet-stream'],
                new StreamingBody(static function () use ($content): \Generator {
                    foreach (str_split($content, 2048) as $chunk) {
                        yield $chunk;
                    }
                }),
            );
        });

        $expected = str_repeat('t', 30000);
        $client = $this->createClient(new HttpClientOptions(
            connectTimeout: 2.0,
            requestTimeout: 5.0,
            verifyPeer: false,
            verifyPeerName: false,
            allowSelfSigned: true,
            http2: true,
            responseBufferThreshold: 0,
        ));
        $url = $this->httpsUrl($server) . '/stream';

        $result = $this->runCoroutine(static function () use ($client, $url, $expected): array {
            $request = new Request(
                'POST',
                $url,
                [],
                new StreamingBody(static function () use ($expected): \Generator {
                    foreach (str_split($expected, 2500) as $chunk) {
                        yield $chunk;
                    }
                }),
            );
            $response = $client->sendRequest($request);
            $stream = $response->getBody();
            $body = '';

            while (true) {
                $chunk = $stream->read(4096);

                if ($chunk === '') {
                    break;
                }

                $body .= $chunk;
            }

            return [
                'protocol' => $response->getProtocolVersion(),
                'body' => $body,
            ];
        });

        self::assertSame('2.0', $result['protocol']);
        self::assertSame('2.0', $received['protocol']);
        self::assertSame(strlen($expected), $received['length']);
        self::assertSame($expected, $result['body']);
    }

    #[Test]
    public function httpsFallsBackToHttp11WhenServerAlpnDoesNotOfferH2(): void
    {
        $server = $this->startTlsServer(['http/1.1']);
        $seenProtocol = null;
        $server->setHandler(static function (ServerRequestInterface $request) use (&$seenProtocol): ResponseInterface {
            $seenProtocol = $request->getProtocolVersion();

            return new Response(200, ['Content-Type' => 'text/plain'], $request->getProtocolVersion());
        });

        $client = $this->createClient($this->insecureTlsClientOptions());
        $url = $this->httpsUrl($server) . '/fallback';
        $response = $this->runCoroutine(static fn (): ResponseInterface => $client->sendRequest(
            new Request('GET', $url),
        ));

        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame('1.1', (string) $response->getBody());
        self::assertSame('1.1', $seenProtocol);
    }

    #[Test]
    public function h2cUpgradeNegotiatesWithRealServerAndReusesConnection(): void
    {
        $server = $this->startPlainServer();
        $connectionCounts = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$connectionCounts, &$server): ResponseInterface {
            $connectionCounts[] = $server->getConnectionCount();

            return new Response(
                200,
                ['Content-Type' => 'text/plain'],
                $request->getProtocolVersion() . ':' . $request->getUri()->getPath(),
            );
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true));
        $url = 'http://' . $server->getHost() . ':' . $server->getPort();

        $result = $this->runCoroutine(static function () use ($client, $url): array {
            $first = $client->sendRequest(new Request('GET', $url . '/first'));
            $futures = [];

            foreach (['/a', '/b'] as $path) {
                $futures[$path] = async(static function () use ($client, $url, $path): array {
                    $response = $client->sendRequest(new Request('GET', $url . $path));

                    return [
                        'protocol' => $response->getProtocolVersion(),
                        'body' => (string) $response->getBody(),
                    ];
                });
            }

            $parallel = [];

            foreach ($futures as $path => $future) {
                $parallel[$path] = $future->await();
            }

            return [
                'firstProtocol' => $first->getProtocolVersion(),
                'firstBody' => (string) $first->getBody(),
                'parallel' => $parallel,
            ];
        });

        self::assertSame('2.0', $result['firstProtocol']);
        self::assertSame('2.0:/first', $result['firstBody']);
        self::assertSame('2.0', $result['parallel']['/a']['protocol']);
        self::assertSame('2.0:/a', $result['parallel']['/a']['body']);
        self::assertSame('2.0', $result['parallel']['/b']['protocol']);
        self::assertSame('2.0:/b', $result['parallel']['/b']['body']);
        if ($connectionCounts === []) {
            self::fail('Expected at least one connection count');
        }

        self::assertSame(1, max($connectionCounts));
        self::assertSame(1, min($connectionCounts));
    }

    #[Test]
    public function h2cUpgradeFallsBackToHttp11WhenServerDisablesHttp2(): void
    {
        $server = $this->startPlainServer(new HttpServerOptions(http2Enabled: false));
        $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain'],
            $request->getProtocolVersion() . ':fallback',
        ));

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true));
        $response = $this->runCoroutine(static fn (): ResponseInterface => $client->sendRequest(
            new Request('GET', 'http://' . $server->getHost() . ':' . $server->getPort() . '/plain'),
        ));

        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame('1.1:fallback', (string) $response->getBody());
    }
}
