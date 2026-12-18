<?php

declare(strict_types=1);

namespace Renesans\Http\Message\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UriInterface;
use Renesans\Http\Message\Uri;

final class UriTest extends TestCase
{
    #[Test]
    public function implementsPsrInterface(): void
    {
        self::assertInstanceOf(UriInterface::class, new Uri());
    }

    #[Test]
    public function parsesFullUri(): void
    {
        $uri = new Uri('https://user:pass@example.com:8443/path/to?foo=bar&baz=1#frag');
        self::assertSame('https', $uri->getScheme());
        self::assertSame('user:pass', $uri->getUserInfo());
        self::assertSame('example.com', $uri->getHost());
        self::assertSame(8443, $uri->getPort());
        self::assertSame('/path/to', $uri->getPath());
        self::assertSame('foo=bar&baz=1', $uri->getQuery());
        self::assertSame('frag', $uri->getFragment());
        self::assertSame('user:pass@example.com:8443', $uri->getAuthority());
        self::assertSame('https://user:pass@example.com:8443/path/to?foo=bar&baz=1#frag', (string) $uri);
    }

    #[Test]
    public function emptyUriDefaults(): void
    {
        $uri = new Uri();
        self::assertSame('', $uri->getScheme());
        self::assertSame('', $uri->getAuthority());
        self::assertSame('', $uri->getUserInfo());
        self::assertSame('', $uri->getHost());
        self::assertNull($uri->getPort());
        self::assertSame('', $uri->getPath());
        self::assertSame('', $uri->getQuery());
        self::assertSame('', $uri->getFragment());
        self::assertSame('', (string) $uri);
    }

    #[Test]
    public function parsesRelativeAndEdgeCases(): void
    {
        $uri = new Uri('/path?x=1');
        self::assertSame('/path', $uri->getPath());
        self::assertSame('x=1', $uri->getQuery());
        self::assertSame('/path?x=1', (string) $uri);

        $network = new Uri('//example.org/path');
        self::assertSame('', $network->getScheme());
        self::assertSame('example.org', $network->getHost());
        self::assertSame('/path', $network->getPath());
        self::assertSame('//example.org/path', (string) $network);

        $flag = new Uri('/search?q');
        self::assertSame('q', $flag->getQuery());
        self::assertSame('/search?q', (string) $flag);

        $emptyQuery = new Uri('http://example.com/?');
        self::assertSame('', $emptyQuery->getQuery());
        self::assertSame('http://example.com/', (string) $emptyQuery);

        $rootless = new Uri('foo/bar');
        self::assertSame('foo/bar', $rootless->getPath());
        self::assertSame('foo/bar', (string) $rootless);
    }

    #[Test]
    public function standardPortIsOmitted(): void
    {
        $http = new Uri('http://example.com:80/path');
        self::assertNull($http->getPort());
        self::assertSame('example.com', $http->getAuthority());
        self::assertSame('http://example.com/path', (string) $http);

        $https = new Uri('https://example.com:8443/path');
        self::assertSame(8443, $https->getPort());
        self::assertSame('https://example.com:8443/path', (string) $https);

        $httpsDefault = new Uri('https://example.com:443/path');
        self::assertNull($httpsDefault->getPort());
        self::assertSame('https://example.com/path', (string) $httpsDefault);
    }

    #[Test]
    public function parsesIpv6Host(): void
    {
        $uri = new Uri('http://[::1]:8080/path');
        self::assertSame('[::1]', $uri->getHost());
        self::assertSame(8080, $uri->getPort());
        self::assertSame('[::1]:8080', $uri->getAuthority());
        self::assertSame('http://[::1]:8080/path', (string) $uri);

        $default = new Uri('http://[2001:DB8::1]/');
        self::assertSame('[2001:db8::1]', $default->getHost());
        self::assertSame('http://[2001:db8::1]/', (string) $default);
    }

    #[Test]
    public function parsesUserOnlyAndPasswordOnly(): void
    {
        $userOnly = new Uri('http://user@example.com/');
        self::assertSame('user', $userOnly->getUserInfo());
        self::assertSame('user@example.com', $userOnly->getAuthority());

        $emptyPassword = new Uri('http://user:@example.com/');
        self::assertSame('user:', $emptyPassword->getUserInfo());

        $encoded = new Uri('http://us%20er:p%40ss@example.com/');
        self::assertSame('us er:p@ss', $encoded->getUserInfo());
        self::assertSame('http://us%20er:p%40ss@example.com/', (string) $encoded);
    }

    #[Test]
    public function immutableWithMethods(): void
    {
        $uri = new Uri('http://example.com/path');

        $secure = $uri->withScheme('HTTPS');
        self::assertNotSame($uri, $secure);
        self::assertSame('http', $uri->getScheme());
        self::assertSame('https', $secure->getScheme());

        $withUser = $uri->withUserInfo('alice', 'secret');
        self::assertSame('alice:secret', $withUser->getUserInfo());
        self::assertSame('', $uri->getUserInfo());

        $withHost = $uri->withHost('EXAMPLE.ORG');
        self::assertSame('example.org', $withHost->getHost());
        self::assertSame('example.com', $uri->getHost());

        $withPort = $uri->withPort(8080);
        self::assertSame(8080, $withPort->getPort());
        self::assertNull($uri->getPort());

        $withPath = $uri->withPath('/new');
        self::assertSame('/new', $withPath->getPath());
        self::assertSame('/path', $uri->getPath());

        $withQuery = $uri->withQuery('?a=1');
        self::assertSame('a=1', $withQuery->getQuery());
        self::assertSame('', $uri->getQuery());

        $withFragment = $uri->withFragment('#top');
        self::assertSame('top', $withFragment->getFragment());
        self::assertSame('', $uri->getFragment());
    }

    #[Test]
    public function withSameValuesReturnsSameInstance(): void
    {
        $uri = new Uri('http://user:pass@example.com:8080/path?q=1#f');
        self::assertSame($uri, $uri->withScheme('http'));
        self::assertSame($uri, $uri->withUserInfo('user', 'pass'));
        self::assertSame($uri, $uri->withHost('example.com'));
        self::assertSame($uri, $uri->withPort(8080));
        self::assertSame($uri, $uri->withPath('/path'));
        self::assertSame($uri, $uri->withQuery('q=1'));
        self::assertSame($uri, $uri->withFragment('f'));
    }

    #[Test]
    public function withoutComponentsByEmptyValues(): void
    {
        $uri = new Uri('http://user:pass@example.com:8080/p?q=1#f');
        self::assertSame('', $uri->withUserInfo('')->getUserInfo());
        self::assertSame('', $uri->withHost('')->getAuthority());
        self::assertNull($uri->withPort(null)->getPort());
        self::assertSame('', $uri->withQuery('')->getQuery());
        self::assertSame('', $uri->withFragment('')->getFragment());
        self::assertSame('', $uri->withScheme('')->getScheme());
        self::assertSame('example.com:8080', $uri->withUserInfo('')->getAuthority());
    }

    #[Test]
    public function encodesSpecialCharactersWithoutDoubleEncoding(): void
    {
        $uri = new Uri('http://example.com/a b/c?x=hello world&y=%20#f g');
        self::assertSame('/a%20b/c', $uri->getPath());
        self::assertSame('x=hello%20world&y=%20', $uri->getQuery());
        self::assertSame('f%20g', $uri->getFragment());

        $withPath = (new Uri())->withPath('/уже %20 закодировано');
        self::assertSame('/%D1%83%D0%B6%D0%B5%20%20%20%D0%B7%D0%B0%D0%BA%D0%BE%D0%B4%D0%B8%D1%80%D0%BE%D0%B2%D0%B0%D0%BD%D0%BE', $withPath->getPath());

        $manual = (new Uri())->withPath('/a%2Fb')->withQuery('a=%26b')->withFragment('a%23b');
        self::assertSame('/a%2Fb', $manual->getPath());
        self::assertSame('a=%26b', $manual->getQuery());
        self::assertSame('a%23b', $manual->getFragment());
    }

    #[Test]
    public function encodesInvalidPercentSequences(): void
    {
        $uri = new Uri('http://example.com/100%');
        self::assertSame('/100%25', $uri->getPath());
    }

    #[Test]
    public function pathWithAuthorityGetsLeadingSlash(): void
    {
        $uri = (new Uri('http://example.com'))->withPath('foo');
        self::assertSame('http://example.com/foo', (string) $uri);
    }

    #[Test]
    public function ipv6WithHostNormalizesBrackets(): void
    {
        $uri = (new Uri())->withHost('2001:db8::1');
        self::assertSame('[2001:db8::1]', $uri->getHost());
        self::assertSame('//[2001:db8::1]', (string) $uri);
    }

    #[Test]
    public function invalidSchemeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Uri())->withScheme('1http');
    }

    #[Test]
    public function invalidPortThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Uri())->withPort(70000);
    }

    #[Test]
    public function zeroPortThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Uri())->withPort(0);
    }

    #[Test]
    public function invalidPortInStringThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Uri('http://example.com:99999/');
    }

    #[Test]
    public function invalidIpv6Throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Uri('http://[::1/');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function toStringProvider(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'scheme only' => ['mailto:user@example.com', 'mailto:user@example.com'];
        yield 'host only' => ['//example.com', '//example.com'];
        yield 'query only' => ['?a=1', '?a=1'];
        yield 'fragment only' => ['#frag', '#frag'];
        yield 'ipv6' => ['http://[::1]/x', 'http://[::1]/x'];
        yield 'with query fragment' => ['https://example.com/a?b=c#d', 'https://example.com/a?b=c#d'];
        yield 'user pass' => ['ftp://u:p@example.com/file', 'ftp://u:p@example.com/file'];
        yield 'trailing path' => ['http://example.com/', 'http://example.com/'];
    }

    #[Test]
    #[DataProvider('toStringProvider')]
    public function roundTripsStringRepresentation(string $input, string $expected): void
    {
        self::assertSame($expected, (string) new Uri($input));
    }
}
