<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Client\HttpClientOptions;

final class HttpClientOptionsTest extends TestCase
{
    #[Test]
    public function defaultsAreExposed(): void
    {
        $options = new HttpClientOptions();

        self::assertSame(5.0, $options->connectTimeout);
        self::assertSame(30.0, $options->requestTimeout);
        self::assertSame(30.0, $options->idleTimeout);
        self::assertSame(10, $options->maxRedirects);
        self::assertTrue($options->followRedirects);
        self::assertSame(65536, $options->maxHeaderBytes);
        self::assertSame(16777216, $options->maxResponseBytes);
        self::assertTrue($options->decompress);
        self::assertTrue($options->keepAlive);
        self::assertSame(64, $options->maxIdleConnectionsPerOrigin);
        self::assertSame('Renesans HttpClient/0.1', $options->userAgent);
        self::assertSame([], $options->defaultHeaders);
        self::assertTrue($options->verifyPeer);
        self::assertTrue($options->verifyPeerName);
        self::assertFalse($options->allowSelfSigned);
        self::assertNull($options->caFile);
        self::assertNull($options->caPath);
        self::assertTrue($options->http2);
        self::assertFalse($options->h2c);
        self::assertFalse($options->h2cUpgrade);
        self::assertFalse($options->http2Push);
        self::assertNull($options->acceptEncoding);
        self::assertSame(64, $options->maxConnectionsPerOrigin);
        self::assertSame(256, $options->maxConnectionsTotal);
        self::assertSame(10.0, $options->idleSweepInterval);
        self::assertTrue($options->asyncDns);
        self::assertNull($options->dnsNameserver);
        self::assertSame(2.0, $options->dnsTimeout);
        self::assertNull($options->addressFilter);
    }

    #[Test]
    public function optionCopiesCanDisableRedirectsAndSetAddressFilter(): void
    {
        $seen = [];
        $options = new HttpClientOptions(
            followRedirects: true,
            maxRedirects: 10,
            http2: false,
            asyncDns: false,
            maxResponseBytes: 4096,
        );
        $filter = static function (string $ip) use (&$seen): bool {
            $seen[] = $ip;

            return true;
        };

        $safe = $options->withRedirectsDisabled()->withAddressFilter($filter);

        self::assertFalse($safe->followRedirects);
        self::assertSame(0, $safe->maxRedirects);
        self::assertFalse($safe->http2);
        self::assertFalse($safe->asyncDns);
        self::assertSame(4096, $safe->maxResponseBytes);
        self::assertNotNull($safe->addressFilter);
        self::assertTrue(($safe->addressFilter)('93.184.216.34'));
        self::assertSame(['93.184.216.34'], $seen);

        // Original options are immutable.
        self::assertTrue($options->followRedirects);
        self::assertSame(10, $options->maxRedirects);
        self::assertNull($options->addressFilter);
    }

    #[Test]
    public function acceptsHttp2PushOption(): void
    {
        $options = new HttpClientOptions(http2Push: true);

        self::assertTrue($options->http2Push);
    }

    #[Test]
    public function acceptsAcceptEncodingOption(): void
    {
        self::assertSame('gzip, br', (new HttpClientOptions(acceptEncoding: 'gzip, br'))->acceptEncoding);
        self::assertSame('gzip;q=1.0, *;q=0.5', (new HttpClientOptions(
            acceptEncoding: 'gzip;q=1.0, *;q=0.5',
        ))->acceptEncoding);
        self::assertSame('', (new HttpClientOptions(acceptEncoding: ''))->acceptEncoding);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidAcceptEncodings(): iterable
    {
        yield 'crlf' => ["gzip\r\nX-Injected: yes"];
        yield 'newline' => ["gzip\nbr"];
        yield 'empty item' => ['gzip,,br'];
        yield 'trailing comma' => ['gzip, '];
        yield 'whitespace only' => ['   '];
        yield 'space in coding' => ['gzip br'];
        yield 'missing q value' => ['gzip;q='];
        yield 'invalid q value' => ['gzip;q=2'];
        yield 'malformed parameter' => ['gzip;level'];
        yield 'csv parameter' => ['gzip;q=0.5, br;q=abc'];
    }

    #[Test]
    #[DataProvider('invalidAcceptEncodings')]
    public function rejectsInvalidAcceptEncoding(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpClientOptions(acceptEncoding: $value);
    }

    #[Test]
    public function acceptsZeroTimeoutsAndZeroLimits(): void
    {
        $options = new HttpClientOptions(
            connectTimeout: 0.0,
            requestTimeout: 0.0,
            idleTimeout: 0.0,
            maxRedirects: 0,
            maxIdleConnectionsPerOrigin: 0,
            maxConnectionsPerOrigin: 0,
            maxConnectionsTotal: 0,
            idleSweepInterval: 0.0,
        );

        self::assertSame(0.0, $options->connectTimeout);
        self::assertSame(0.0, $options->requestTimeout);
        self::assertSame(0.0, $options->idleTimeout);
        self::assertSame(0, $options->maxRedirects);
        self::assertSame(0, $options->maxIdleConnectionsPerOrigin);
        self::assertSame(0, $options->maxConnectionsPerOrigin);
        self::assertSame(0, $options->maxConnectionsTotal);
        self::assertSame(0.0, $options->idleSweepInterval);
    }

    #[Test]
    public function rejectsInvalidConnectionLimitAndDnsOptions(): void
    {
        $invalid = [
            static fn () => new HttpClientOptions(maxConnectionsPerOrigin: -1),
            static fn () => new HttpClientOptions(maxConnectionsTotal: -1),
            static fn () => new HttpClientOptions(idleSweepInterval: -0.1),
            static fn () => new HttpClientOptions(idleSweepInterval: INF),
            static fn () => new HttpClientOptions(dnsTimeout: 0.0),
            static fn () => new HttpClientOptions(dnsTimeout: -1.0),
            static fn () => new HttpClientOptions(dnsTimeout: NAN),
            static fn () => new HttpClientOptions(dnsNameserver: ''),
            static fn () => new HttpClientOptions(dnsNameserver: '   '),
        ];

        foreach ($invalid as $case) {
            try {
                $case();
                self::fail('Invalid options were accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function invalidTimeouts(): iterable
    {
        yield 'negative connect' => [-0.1];
        yield 'infinite' => [INF];
        yield 'nan' => [NAN];
    }

    #[Test]
    #[DataProvider('invalidTimeouts')]
    public function rejectsInvalidConnectTimeout(float $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpClientOptions(connectTimeout: $value);
    }

    #[Test]
    public function rejectsInvalidRequestTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpClientOptions(requestTimeout: -1.0);
    }

    #[Test]
    public function rejectsInvalidIdleTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpClientOptions(idleTimeout: INF);
    }

    #[Test]
    public function rejectsNegativeMaxRedirects(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpClientOptions(maxRedirects: -1);
    }

    #[Test]
    public function rejectsZeroMaxHeaderBytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpClientOptions(maxHeaderBytes: 0);
    }

    #[Test]
    public function rejectsZeroMaxResponseBytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpClientOptions(maxResponseBytes: 0);
    }

    #[Test]
    public function rejectsNegativeMaxIdleConnections(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpClientOptions(maxIdleConnectionsPerOrigin: -1);
    }

    #[Test]
    public function rejectsUserAgentWithNewline(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpClientOptions(userAgent: "Agent\r\nInjected: yes");
    }

    #[Test]
    public function acceptsValidDefaultHeaders(): void
    {
        $options = new HttpClientOptions(defaultHeaders: [
            'X-One' => 'value',
            'X-Multi' => ['a', 'b'],
        ]);

        self::assertSame(['X-One' => 'value', 'X-Multi' => ['a', 'b']], $options->defaultHeaders);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidDefaultHeaders(): iterable
    {
        yield 'space in name' => ['Bad Name', 'x'];
        yield 'empty name' => ['', 'x'];
        yield 'crlf in name' => ["X-Test\r\n", 'x'];
        yield 'newline in value' => ['X-Test', "a\nb"];
        yield 'crlf in value' => ['X-Test', "a\r\nb"];
        yield 'non-string value' => ['X-Test', 123];
        yield 'non-list array' => ['X-Test', ['a' => 'b']];
        yield 'nested array item' => ['X-Test', ['a', 5]];
        yield 'list with newline' => ['X-Test', ['ok', "bad\r\n"]];
    }

    #[Test]
    #[DataProvider('invalidDefaultHeaders')]
    public function rejectsInvalidDefaultHeaders(string $name, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpClientOptions(defaultHeaders: [$name => $value]);
    }
}
