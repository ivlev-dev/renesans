<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\HttpServerOptions;

final class HttpServerOptionsTest extends TestCase
{
    #[Test]
    public function defaultsAreValid(): void
    {
        $options = new HttpServerOptions();

        $this->assertSame(8192, $options->maxRequestLineBytes);
        $this->assertSame(65536, $options->maxHeaderBytes);
        $this->assertSame(100, $options->maxHeaderCount);
        $this->assertSame(16777216, $options->maxBodyBytes);
        $this->assertSame(30.0, $options->keepAliveTimeout);
        $this->assertSame(8192, $options->readChunkSize);
        $this->assertTrue($options->includeDateHeader);
        $this->assertSame(10.0, $options->requestHeaderTimeout);
        $this->assertSame(30.0, $options->requestBodyTimeout);
        $this->assertSame(8, $options->maxLeadingEmptyLines);
    }

    #[Test]
    public function invalidValuesAreRejected(): void
    {
        $cases = [
            static fn () => new HttpServerOptions(maxRequestLineBytes: 0),
            static fn () => new HttpServerOptions(maxHeaderBytes: 0),
            static fn () => new HttpServerOptions(maxHeaderCount: 0),
            static fn () => new HttpServerOptions(maxBodyBytes: -1),
            static fn () => new HttpServerOptions(keepAliveTimeout: -0.1),
            static fn () => new HttpServerOptions(keepAliveTimeout: \INF),
            static fn () => new HttpServerOptions(keepAliveTimeout: \NAN),
            static fn () => new HttpServerOptions(readChunkSize: 0),
            static fn () => new HttpServerOptions(requestHeaderTimeout: -0.1),
            static fn () => new HttpServerOptions(requestHeaderTimeout: \INF),
            static fn () => new HttpServerOptions(requestBodyTimeout: -0.1),
            static fn () => new HttpServerOptions(requestBodyTimeout: \NAN),
            static fn () => new HttpServerOptions(maxLeadingEmptyLines: -1),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
