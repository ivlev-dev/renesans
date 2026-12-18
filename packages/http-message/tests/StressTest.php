<?php

declare(strict_types=1);

namespace Renesans\Http\Message\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;

final class StressTest extends TestCase
{
    #[Test]
    public function tenThousandHeaderAndAttributeClones(): void
    {
        $request = new ServerRequest('GET', 'http://example.com/');

        $startMemory = memory_get_usage();
        $current = $request;
        for ($i = 0; $i < 10000; $i++) {
            $current = $current
                ->withHeader('X-Counter', (string) $i)
                ->withAttribute('counter', $i);
            if ($i % 1000 === 0) {
                unset($current);
                $current = $request
                    ->withHeader('X-Counter', (string) $i)
                    ->withAttribute('counter', $i);
            }
        }

        self::assertSame('9999', $current->getHeaderLine('X-Counter'));
        self::assertSame(9999, $current->getAttribute('counter'));
        self::assertSame('', $request->getHeaderLine('X-Counter'));
        self::assertNull($request->getAttribute('counter'));

        $memoryGrowth = memory_get_usage() - $startMemory;
        self::assertLessThan(64 * 1024 * 1024, $memoryGrowth);
    }

    #[Test]
    public function manyDistinctHeadersAndAttributesStayConsistent(): void
    {
        $request = new ServerRequest('GET', 'http://example.com/');
        for ($i = 0; $i < 1000; $i++) {
            $request = $request
                ->withHeader('X-Header-' . $i, 'value-' . $i)
                ->withAttribute('attr-' . $i, $i);
        }

        self::assertCount(1001, $request->getHeaders());
        self::assertCount(1000, $request->getAttributes());
        self::assertSame('value-500', $request->getHeaderLine('x-header-500'));
        self::assertSame(500, $request->getAttribute('attr-500'));
    }
}
