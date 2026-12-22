<?php

declare(strict_types=1);

namespace Renesans\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\PushRequest;
use Renesans\Http\StreamingBody;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;
use Time\Duration;

use function Renesans\Coroutine\async;

final class Http2PushIntegrationTest extends TestCase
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

        $base = sys_get_temp_dir() . '/renesans-push-it-' . bin2hex(random_bytes(8));
        $certFile = $base . '.crt';
        $keyFile = $base . '.key';

        if (file_put_contents($certFile, $certPem) === false || file_put_contents($keyFile, $keyPem) === false) {
            self::fail('Failed to write certificate files');
        }

        $this->tempFiles[] = $certFile;
        $this->tempFiles[] = $keyFile;

        return ['cert' => $certFile, 'key' => $keyFile];
    }

    private function startPlainServer(): HttpServer
    {
        $server = new HttpServer('127.0.0.1:0', null, $this->loop);
        $server->start();
        $this->servers[] = $server;

        return $server;
    }

    private function startTlsServer(): HttpServer
    {
        $cert = $this->createCertificate();
        $server = new HttpServer(
            '127.0.0.1:0',
            new ServerOptions(tls: new TlsOptions(
                localCert: $cert['cert'],
                localKey: $cert['key'],
                alpnProtocols: ['h2', 'http/1.1'],
            )),
            $this->loop,
        );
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

    /**
     * @return array{main: ResponseInterface, mainBody: string, pushed: list<array{request: RequestInterface, response: ResponseInterface}>, serverHookCalls: list<string>}
     */
    private function runPushScenario(HttpServer $server, HttpClient $client, string $baseUrl): array
    {
        $pushed = [];
        $serverHookCalls = [];
        $client->setPushHandler(static function (RequestInterface $request, ResponseInterface $response) use (&$pushed): void {
            $pushed[] = ['request' => $request, 'response' => $response];
        });
        $server->setPushHandler(static function (ServerRequestInterface $request) use (&$serverHookCalls): iterable {
            $serverHookCalls[] = $request->getMethod() . ' ' . $request->getUri()->getPath();

            if ($request->getUri()->getPath() !== '/index') {
                return [];
            }

            return [
                new PushRequest('/style.css', 'GET', ['Accept' => 'text/css']),
                new PushRequest('/empty', 'HEAD'),
            ];
        });
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/style.css') {
                return new Response(200, ['Content-Type' => 'text/css'], 'body{color:red}');
            }

            if ($path === '/empty') {
                return new Response(204, ['X-Empty' => 'yes']);
            }

            return new Response(200, ['Content-Type' => 'text/html'], 'index:' . $request->getProtocolVersion());
        });

        $outcome = $this->runCoroutine(static function () use ($client, $baseUrl): array {
            $response = $client->sendRequest(new Request('GET', $baseUrl . '/index'));

            return [
                'response' => $response,
                'body' => (string) $response->getBody(),
            ];
        });

        $deadline = hrtime(true) + 2_000_000_000;

        while (count($pushed) < 2 && hrtime(true) < $deadline) {
            $this->loop->runOnce(Duration::fromMilliseconds(5));
        }

        return [
            'main' => $outcome['response'],
            'mainBody' => $outcome['body'],
            'pushed' => $pushed,
            'serverHookCalls' => $serverHookCalls,
        ];
    }

    #[Test]
    public function h2cPushDeliversPromisedRequestsAndResponses(): void
    {
        $server = $this->startPlainServer();
        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));

        $result = $this->runPushScenario(
            $server,
            $client,
            'http://' . $server->getHost() . ':' . $server->getPort(),
        );

        self::assertSame('2.0', $result['main']->getProtocolVersion());
        self::assertSame('index:2.0', $result['mainBody']);
        self::assertSame(['GET /index'], $result['serverHookCalls']);
        self::assertCount(2, $result['pushed']);

        $byPath = [];

        foreach ($result['pushed'] as $push) {
            $byPath[$push['request']->getUri()->getPath()] = $push;
        }

        self::assertArrayHasKey('/style.css', $byPath);
        self::assertArrayHasKey('/empty', $byPath);
        self::assertSame('GET', $byPath['/style.css']['request']->getMethod());
        self::assertSame('2.0', $byPath['/style.css']['request']->getProtocolVersion());
        self::assertSame('text/css', $byPath['/style.css']['request']->getHeaderLine('Accept'));
        self::assertSame('2.0', $byPath['/style.css']['response']->getProtocolVersion());
        self::assertSame(200, $byPath['/style.css']['response']->getStatusCode());
        self::assertSame('body{color:red}', (string) $byPath['/style.css']['response']->getBody());
        self::assertSame('HEAD', $byPath['/empty']['request']->getMethod());
        self::assertSame(204, $byPath['/empty']['response']->getStatusCode());
        self::assertSame('yes', $byPath['/empty']['response']->getHeaderLine('X-Empty'));
        self::assertSame('', (string) $byPath['/empty']['response']->getBody());
    }

    #[Test]
    public function tlsAlpnPushDeliversPromisedResponses(): void
    {
        $server = $this->startTlsServer();
        $client = $this->createClient(new HttpClientOptions(
            connectTimeout: 2.0,
            requestTimeout: 5.0,
            verifyPeer: false,
            verifyPeerName: false,
            allowSelfSigned: true,
            http2: true,
            http2Push: true,
        ));

        $result = $this->runPushScenario(
            $server,
            $client,
            'https://' . $server->getHost() . ':' . $server->getPort(),
        );

        self::assertSame('2.0', $result['main']->getProtocolVersion());
        self::assertSame('index:2.0', $result['mainBody']);
        self::assertSame(['GET /index'], $result['serverHookCalls']);
        self::assertCount(2, $result['pushed']);
    }

    #[Test]
    public function pushIsDisabledByDefaultForClient(): void
    {
        $server = $this->startPlainServer();
        $hookCalls = [];
        $server->setPushHandler(static function () use (&$hookCalls): iterable {
            $hookCalls[] = 'called';

            return [new PushRequest('/asset')];
        });
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $response = $this->runCoroutine(static fn (): ResponseInterface => $client->sendRequest(
            new Request('GET', 'http://' . $server->getHost() . ':' . $server->getPort() . '/index'),
        ));

        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('ok', (string) $response->getBody());
        self::assertSame([], $hookCalls);
    }

    #[Test]
    public function h2cUpgradeWithBodyAndPushWorksEndToEnd(): void
    {
        $server = $this->startPlainServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/asset') {
                return new Response(200, ['Content-Type' => 'text/plain'], 'asset');
            }

            return new Response(
                200,
                ['Content-Type' => 'text/plain'],
                'main:' . $request->getProtocolVersion() . ':' . (string) $request->getBody(),
            );
        });
        $server->setPushHandler(static function (ServerRequestInterface $request): iterable {
            if ($request->getUri()->getPath() !== '/upload') {
                return [];
            }

            return [new PushRequest('/asset')];
        });

        $pushed = [];
        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, http2Push: true));
        $client->setPushHandler(static function (RequestInterface $request, ResponseInterface $response) use (&$pushed): void {
            $pushed[] = ['request' => $request, 'response' => $response];
        });
        $payload = str_repeat('p', 50000);
        $base = 'http://' . $server->getHost() . ':' . $server->getPort();

        $result = $this->runCoroutine(static function () use ($client, $base, $payload): array {
            $request = new Request(
                'POST',
                $base . '/upload',
                [],
                new StreamingBody(static function () use ($payload): \Generator {
                    foreach (str_split($payload, 4096) as $chunk) {
                        yield $chunk;
                    }
                }),
            );
            $response = $client->sendRequest($request);

            return [
                'protocol' => $response->getProtocolVersion(),
                'body' => (string) $response->getBody(),
            ];
        });

        $deadline = hrtime(true) + 2_000_000_000;

        while ($pushed === [] && hrtime(true) < $deadline) {
            $this->loop->runOnce(Duration::fromMilliseconds(5));
        }

        self::assertSame('2.0', $result['protocol']);
        self::assertSame('main:2.0:' . $payload, $result['body']);
        self::assertCount(1, $pushed);
        self::assertSame('/asset', $pushed[0]['request']->getUri()->getPath());
        self::assertSame('2.0', $pushed[0]['request']->getProtocolVersion());
        self::assertSame('2.0', $pushed[0]['response']->getProtocolVersion());
        self::assertSame('asset', (string) $pushed[0]['response']->getBody());
    }

    #[Test]
    public function h2cUpgradeSupportsRequestBodiesWithRealServer(): void
    {
        $server = $this->startPlainServer();
        $seen = [];

        $server->setHandler(static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
            $body = $request->getBody();
            $content = '';

            while (true) {
                $chunk = $body->read(4096);

                if ($chunk === '') {
                    break;
                }

                $content .= $chunk;
            }

            $seen['protocol'] = $request->getProtocolVersion();
            $seen['length'] = strlen($content);
            $seen['body'] = $content;

            return new Response(
                200,
                ['Content-Type' => 'text/plain'],
                new StreamingBody(static function () use ($content): \Generator {
                    foreach (str_split($content, 4096) as $chunk) {
                        yield $chunk;
                    }
                }),
            );
        });

        $expected = str_repeat('u', 120000);
        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true));
        $base = 'http://' . $server->getHost() . ':' . $server->getPort();

        $result = $this->runCoroutine(static function () use ($client, $base, $expected): array {
            $request = new Request(
                'POST',
                $base . '/upload',
                [],
                new StreamingBody(static function () use ($expected): \Generator {
                    foreach (str_split($expected, 5000) as $chunk) {
                        yield $chunk;
                    }
                }),
            );
            $response = $client->sendRequest($request);
            $stream = $response->getBody();
            $body = '';

            while (true) {
                $chunk = $stream->read(8192);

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
        self::assertSame('2.0', $seen['protocol']);
        self::assertSame(strlen($expected), $seen['length']);
        self::assertSame($expected, $seen['body']);
        self::assertSame($expected, $result['body']);
    }
}
