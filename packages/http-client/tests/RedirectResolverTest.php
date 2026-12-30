<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Client\Internal\RedirectResolver;
use Renesans\Http\Message\Uri;

final class RedirectResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function locations(): iterable
    {
        $base = 'http://example.com/a/b?x=1';

        yield 'absolute' => [$base, 'https://other.test/z#frag', 'https://other.test/z'];
        yield 'scheme relative' => [$base, '//cdn.test/p?q=1', 'http://cdn.test/p?q=1'];
        yield 'absolute path' => [$base, '/abs', 'http://example.com/abs'];
        yield 'absolute path with query' => [$base, '/abs?q=2', 'http://example.com/abs?q=2'];
        yield 'relative' => [$base, 'rel', 'http://example.com/a/rel'];
        yield 'parent' => [$base, '../up', 'http://example.com/up'];
        yield 'dot segments' => [$base, 'sub/./x/../y', 'http://example.com/a/sub/y'];
        yield 'query only' => [$base, '?query=2', 'http://example.com/a/b?query=2'];
        yield 'fragment only' => [$base, '#section', 'http://example.com/a/b?x=1'];
        yield 'path drops old query' => [$base, 'rel', 'http://example.com/a/rel'];
        yield 'root relative empty base path' => ['http://example.com', 'next', 'http://example.com/next'];
        yield 'empty location strips fragment' => ['http://example.com/a#f', '', 'http://example.com/a'];
        yield 'relative with fragment' => [$base, 'rel#frag', 'http://example.com/a/rel'];
        yield 'absolute path preserves double slash' => [$base, '/a//b', 'http://example.com/a//b'];
        yield 'dot segment preserves empty segment' => [$base, '/a//b/../c', 'http://example.com/a//c'];
        yield 'dot segment after empty segment' => [$base, '/a//./b', 'http://example.com/a//b'];
        yield 'relative preserves double slash' => [$base, 'sub//x', 'http://example.com/a/sub//x'];
    }

    #[Test]
    #[DataProvider('locations')]
    public function resolvesRelativeLocation(string $base, string $location, string $expected): void
    {
        $resolved = RedirectResolver::resolve(new Uri($base), $location);

        self::assertSame($expected, (string) $resolved);
        self::assertSame('', $resolved->getFragment());
    }
}
