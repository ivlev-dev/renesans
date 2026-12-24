<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Server\ServerOptions;

require_once __DIR__ . '/ServerTestCase.php';

final class ServerOptionsTest extends TestCase
{
    #[Test]
    public function defaultsAreApplied(): void
    {
        $options = new ServerOptions();

        $this->assertSame(511, $options->backlog);
        $this->assertSame(10000, $options->maxConnections);
        $this->assertSame(15.0, $options->readTimeout);
        $this->assertSame(30.0, $options->writeTimeout);
        $this->assertSame(60.0, $options->idleTimeout);
        $this->assertSame(65536, $options->readChunkSize);
        $this->assertFalse($options->reusePort);
    }

    #[Test]
    public function customValuesAreStored(): void
    {
        $options = new ServerOptions(
            backlog: 128,
            maxConnections: 10,
            readTimeout: 0.5,
            writeTimeout: 1.5,
            readChunkSize: 4096,
            reusePort: true,
            idleTimeout: 2.5,
        );

        $this->assertSame(128, $options->backlog);
        $this->assertSame(10, $options->maxConnections);
        $this->assertSame(0.5, $options->readTimeout);
        $this->assertSame(1.5, $options->writeTimeout);
        $this->assertSame(2.5, $options->idleTimeout);
        $this->assertSame(4096, $options->readChunkSize);
        $this->assertTrue($options->reusePort);
    }

    #[Test]
    public function zeroBacklogAndZeroTimeoutsAreAllowed(): void
    {
        $options = new ServerOptions(backlog: 0, readTimeout: 0.0, writeTimeout: 0.0, readChunkSize: 1);

        $this->assertSame(0, $options->backlog);
        $this->assertSame(1, $options->readChunkSize);
        $this->assertSame(0.0, $options->readTimeout);
        $this->assertSame(0.0, $options->writeTimeout);
    }

    #[Test]
    public function zeroReadTimeoutWithoutFiniteFallbackIsRejectedByDefault(): void
    {
        try {
            new ServerOptions(readTimeout: 0.0, writeTimeout: 1.0, idleTimeout: 0.0);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('Read timeout', $error->getMessage());
        }
    }

    #[Test]
    public function zeroWriteTimeoutWithoutFiniteFallbackIsRejectedByDefault(): void
    {
        try {
            new ServerOptions(readTimeout: 1.0, writeTimeout: 0.0, idleTimeout: 0.0);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('Write timeout', $error->getMessage());
        }
    }

    #[Test]
    public function infiniteTimeoutsRequireExplicitOptIn(): void
    {
        $options = new ServerOptions(readTimeout: 0.0, writeTimeout: 0.0, idleTimeout: 0.0, allowInfiniteTimeouts: true);

        $this->assertSame(0.0, $options->readTimeout);
        $this->assertSame(0.0, $options->writeTimeout);
        $this->assertTrue($options->allowInfiniteTimeouts);
    }

    #[Test]
    public function zeroReadTimeoutFallsBackToIdleTimeout(): void
    {
        $options = new ServerOptions(readTimeout: 0.0, idleTimeout: 0.05);

        $this->assertSame(0.0, $options->readTimeout);
        $this->assertSame(0.05, $options->idleTimeout);
    }

    #[Test]
    public function negativeBacklogIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ServerOptions(backlog: -1);
    }

    #[Test]
    public function zeroMaxConnectionsIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ServerOptions(maxConnections: 0);
    }

    #[Test]
    public function negativeReadTimeoutIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ServerOptions(readTimeout: -0.1);
    }

    #[Test]
    public function nonFiniteReadTimeoutIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ServerOptions(readTimeout: \NAN);
    }

    #[Test]
    public function infiniteWriteTimeoutIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ServerOptions(writeTimeout: \INF);
    }

    #[Test]
    public function negativeIdleTimeoutIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ServerOptions(idleTimeout: -0.1);
    }

    #[Test]
    public function nonFiniteIdleTimeoutIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ServerOptions(idleTimeout: \INF);
    }

    #[Test]
    public function zeroReadChunkSizeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ServerOptions(readChunkSize: 0);
    }
}
