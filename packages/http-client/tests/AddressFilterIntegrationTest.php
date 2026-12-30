<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\HostResolver;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\EventLoop\Loop;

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
    public function canonicalizesIpLiteralsBeforeFilteringAndPinning(): void
    {
        self::assertSame('127.0.0.1', HostResolver::canonicalizeAddress('::ffff:127.0.0.1'));
        self::assertSame('127.0.0.1', HostResolver::canonicalizeAddress('::ffff:7f00:1'));
        self::assertSame('::1', HostResolver::canonicalizeAddress('0:0:0:0:0:0:0:1'));
        self::assertSame('2001:db8::1', HostResolver::canonicalizeAddress('2001:0db8:0:0::1'));
        self::assertSame('fe80::1%eth0', HostResolver::canonicalizeAddress('fe80::1%eth0'));
        self::assertNull(HostResolver::canonicalizeAddress('not-an-ip'));

        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'mapped-ok'));
        $seenIps = [];
        $client = $this->createClient(new HttpClientOptions(
            http2: false,
            addressFilter: static function (string $ip) use (&$seenIps): bool {
                $seenIps[] = $ip;

                return $ip === '127.0.0.1';
            },
        ));
        $response = $client->sendRequest(new Request(
            'GET',
            'http://[::ffff:127.0.0.1]:' . $server->getPort() . '/mapped',
        ));
        self::assertSame('mapped-ok', (string) $response->getBody());
        self::assertSame(['127.0.0.1'], $seenIps);

        $blocked = $this->createClient(new HttpClientOptions(
            http2: false,
            addressFilter: static fn (string $ip): bool => $ip !== '127.0.0.1',
        ));

        try {
            $blocked->sendRequest(new Request(
                'GET',
                'http://[::ffff:127.0.0.1]:' . $server->getPort() . '/blocked',
            ));
            self::fail('Expected blocked mapped address');
        } catch (NetworkException $error) {
            self::assertStringContainsString('blocked', $error->getMessage());
            self::assertStringContainsString('127.0.0.1', $error->getMessage());
        }

        $seenIpv6 = [];
        $alternate = $this->createClient(new HttpClientOptions(
            http2: false,
            connectTimeout: 0.2,
            addressFilter: static function (string $ip) use (&$seenIpv6): bool {
                $seenIpv6[] = $ip;

                return true;
            },
        ));

        try {
            $alternate->sendRequest(new Request(
                'GET',
                'http://[0:0:0:0:0:0:0:1]:' . $server->getPort() . '/v6',
            ));
        } catch (\Renesans\Http\Client\Exception\HttpClientException) {
        }

        self::assertSame(['::1'], $seenIpv6);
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
