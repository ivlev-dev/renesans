<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\Exception\TooManyRedirectsException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;

final class RedirectIntegrationTest extends HttpClientTestCase
{
    #[Test]
    public function followsRelativeRedirects(): void
    {
        $server = $this->startHttpServer();
        $visited = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$visited): ResponseInterface {
            $path = $request->getUri()->getPath();
            $visited[] = $path . ($request->getUri()->getQuery() !== '' ? '?' . $request->getUri()->getQuery() : '');

            return match ($path) {
                '/start' => new Response(302, ['Location' => '/step?x=1'], ''),
                '/step' => new Response(301, ['Location' => 'final'], ''),
                '/final' => new Response(200, [], 'final:' . $request->getUri()->getQuery()),
                default => new Response(404, [], 'missing'),
            };
        });

        $client = $this->createClient();
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/start'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('final:', (string) $response->getBody());
        self::assertSame(['/start', '/step?x=1', '/final'], $visited);
    }

    #[Test]
    public function redirectStatusesChangeMethodAndBodyAsRequired(): void
    {
        $server = $this->startHttpServer();
        $log = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$log): ResponseInterface {
            $path = $request->getUri()->getPath();
            $log[$path] = [
                'method' => $request->getMethod(),
                'body' => (string) $request->getBody(),
            ];

            $redirect = match ($path) {
                '/r301' => [301, '/final301'],
                '/r302' => [302, '/final302'],
                '/r303' => [303, '/final303'],
                '/r307' => [307, '/final307'],
                '/r308' => [308, '/final308'],
                default => null,
            };

            if ($redirect !== null) {
                return new Response($redirect[0], ['Location' => $redirect[1]], '');
            }

            return new Response(200, [], 'done:' . $path);
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        foreach (['/r301', '/r302', '/r303', '/r307', '/r308'] as $path) {
            $response = $client->sendRequest(new Request(
                'POST',
                $base . $path,
                ['Content-Type' => 'text/plain'],
                new Stream('abc'),
            ));
            self::assertSame(200, $response->getStatusCode());
        }

        self::assertSame(['method' => 'GET', 'body' => ''], $log['/final301']);
        self::assertSame(['method' => 'GET', 'body' => ''], $log['/final302']);
        self::assertSame(['method' => 'GET', 'body' => ''], $log['/final303']);
        self::assertSame(['method' => 'POST', 'body' => 'abc'], $log['/final307']);
        self::assertSame(['method' => 'POST', 'body' => 'abc'], $log['/final308']);
    }

    #[Test]
    public function tooManyRedirectsThrowsException(): void
    {
        $server = $this->startHttpServer();
        $requests = 0;
        $server->setHandler(static function () use (&$requests): ResponseInterface {
            $requests++;

            return new Response(302, ['Location' => '/loop'], '');
        });

        $client = $this->createClient(new HttpClientOptions(maxRedirects: 2));

        try {
            $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/loop'));
            self::fail('Expected TooManyRedirectsException');
        } catch (TooManyRedirectsException $error) {
            self::assertStringContainsString('2', $error->getMessage());
        }

        self::assertSame(3, $requests);
    }

    #[Test]
    public function disabledRedirectsReturnsRedirectResponseAsIs(): void
    {
        $server = $this->startHttpServer();
        $requests = 0;
        $server->setHandler(static function () use (&$requests): ResponseInterface {
            $requests++;

            return new Response(302, ['Location' => '/next'], '');
        });

        $client = $this->createClient(new HttpClientOptions(followRedirects: false));
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/start'));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/next', $response->getHeaderLine('Location'));
        self::assertSame(1, $requests);
    }

    #[Test]
    public function redirectWithoutLocationIsReturnedAsIs(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(302, [], 'no location'));

        $client = $this->createClient();
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/start'));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('no location', (string) $response->getBody());
    }

    #[Test]
    public function crossOriginRedirectStripsSensitiveHeadersAndUpdatesHost(): void
    {
        $serverB = $this->startHttpServer();
        $seenB = [];
        $serverB->setHandler(static function (ServerRequestInterface $request) use (&$seenB): ResponseInterface {
            $seenB = [
                'authorization' => $request->getHeaderLine('Authorization'),
                'proxyAuthorization' => $request->getHeaderLine('Proxy-Authorization'),
                'cookie' => $request->getHeaderLine('Cookie'),
                'keep' => $request->getHeaderLine('X-Keep'),
                'host' => $request->getHeaderLine('Host'),
            ];

            return new Response(200, [], 'cross-ok');
        });

        $serverA = $this->startHttpServer();
        $serverA->setHandler(function () use ($serverB): ResponseInterface {
            return new Response(302, ['Location' => $this->serverUrl($serverB) . '/target'], '');
        });

        $client = $this->createClient();
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($serverA) . '/start', [
            'Authorization' => 'Bearer secret',
            'Proxy-Authorization' => 'Basic hidden',
            'Cookie' => 'session=1',
            'X-Keep' => 'yes',
        ]));

        self::assertSame('cross-ok', (string) $response->getBody());
        self::assertSame('', $seenB['authorization']);
        self::assertSame('', $seenB['proxyAuthorization']);
        self::assertSame('', $seenB['cookie']);
        self::assertSame('yes', $seenB['keep']);
        self::assertSame('127.0.0.1:' . $serverB->getPort(), $seenB['host']);
    }

    #[Test]
    public function crossOriginRedirectStripsSensitiveDefaultHeadersAndConfiguredHeaders(): void
    {
        $seenB = [];
        $serverB = $this->startHttpServer();
        $serverB->setHandler(static function (ServerRequestInterface $request) use (&$seenB): ResponseInterface {
            $seenB = [
                'authorization' => $request->getHeaderLine('Authorization'),
                'proxyAuthorization' => $request->getHeaderLine('Proxy-Authorization'),
                'cookie' => $request->getHeaderLine('Cookie'),
                'apiKey' => $request->getHeaderLine('X-Api-Key'),
                'requestCredential' => $request->getHeaderLine('X-Request-Cred'),
                'keep' => $request->getHeaderLine('X-Keep'),
            ];

            return new Response(200, [], 'cross-defaults-ok');
        });

        $seenA = [];
        $serverA = $this->startHttpServer();
        $serverA->setHandler(function (ServerRequestInterface $request) use ($serverB, &$seenA): ResponseInterface {
            $seenA = [
                'authorization' => $request->getHeaderLine('Authorization'),
                'cookie' => $request->getHeaderLine('Cookie'),
                'apiKey' => $request->getHeaderLine('X-Api-Key'),
            ];

            return new Response(302, ['Location' => $this->serverUrl($serverB) . '/target'], '');
        });

        $client = $this->createClient(new HttpClientOptions(
            defaultHeaders: [
                'Authorization' => 'Bearer default-secret',
                'Proxy-Authorization' => 'Basic default-proxy',
                'Cookie' => 'session=default',
                'X-Api-Key' => 'default-api-key',
                'X-Keep' => 'default-keep',
            ],
            sensitiveHeaders: [
                'Authorization',
                'Proxy-Authorization',
                'Cookie',
                'X-Api-Key',
                'X-Request-Cred',
            ],
        ));
        $response = $client->sendRequest(new Request(
            'GET',
            $this->serverUrl($serverA) . '/start',
            ['X-Request-Cred' => 'request-credential'],
        ));

        self::assertSame('cross-defaults-ok', (string) $response->getBody());
        self::assertSame('Bearer default-secret', $seenA['authorization']);
        self::assertSame('session=default', $seenA['cookie']);
        self::assertSame('default-api-key', $seenA['apiKey']);
        self::assertSame('', $seenB['authorization']);
        self::assertSame('', $seenB['proxyAuthorization']);
        self::assertSame('', $seenB['cookie']);
        self::assertSame('', $seenB['apiKey']);
        self::assertSame('', $seenB['requestCredential']);
        self::assertSame('default-keep', $seenB['keep']);
    }

    #[Test]
    public function sameOriginRedirectPreservesSensitiveHeaders(): void
    {
        $server = $this->startHttpServer();
        $seen = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
            if ($request->getUri()->getPath() === '/start') {
                // Consume the request body so the server keeps this connection alive.
                (string) $request->getBody();

                return new Response(307, ['Location' => '/target'], '');
            }

            $seen = [
                'authorization' => $request->getHeaderLine('Authorization'),
                'cookie' => $request->getHeaderLine('Cookie'),
                'method' => $request->getMethod(),
                'body' => (string) $request->getBody(),
            ];

            return new Response(200, [], 'same-ok');
        });

        $client = $this->createClient();
        $response = $client->sendRequest(new Request(
            'POST',
            $this->serverUrl($server) . '/start',
            ['Authorization' => 'Bearer keep', 'Cookie' => 'a=1'],
            new Stream('data'),
        ));

        self::assertSame('same-ok', (string) $response->getBody());
        self::assertSame('Bearer keep', $seen['authorization']);
        self::assertSame('a=1', $seen['cookie']);
        self::assertSame('POST', $seen['method']);
        self::assertSame('data', $seen['body']);
    }

    #[Test]
    public function redirectToUnsupportedSchemeThrowsRequestException(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(
            302,
            ['Location' => 'ftp://example.com/file'],
            '',
        ));

        $client = $this->createClient();

        $this->expectException(RequestException::class);
        $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/start'));
    }
}
