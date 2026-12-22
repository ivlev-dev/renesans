<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;

final class AddressFilterIntegrationTest extends HttpClientTestCase
{
    #[Test]
    public function rejectsBlockedAddressBeforeConnecting(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'must-not-connect'));

        $client = $this->createClient(new HttpClientOptions(
            http2: false,
            addressFilter: static fn (string $ip): bool => $ip !== '127.0.0.1',
        ));

        try {
            $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/blocked'));
            self::fail('Expected blocked address rejection');
        } catch (NetworkException $error) {
            self::assertStringContainsString('blocked', $error->getMessage());
        }

        self::assertSame(0, $server->getConnectionCount());
    }

    #[Test]
    public function pinsValidatedAddressForLocalhostAndPreservesHostHeader(): void
    {
        $seenIps = [];
        $host = null;
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request) use (&$host): ResponseInterface {
            $host = $request->getHeaderLine('Host');

            return new Response(200, [], 'ok');
        });

        $client = $this->createClient(new HttpClientOptions(
            http2: false,
            addressFilter: static function (string $ip) use (&$seenIps): bool {
                $seenIps[] = $ip;

                return $ip === '127.0.0.1';
            },
        ));

        $response = $client->sendRequest(new Request(
            'GET',
            'http://localhost:' . $server->getPort() . '/pinned',
        ));

        self::assertSame('ok', (string) $response->getBody());
        self::assertSame(['127.0.0.1'], $seenIps);
        self::assertSame('localhost:' . $server->getPort(), $host ?? null);
    }
}
