<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Internal;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Uri;
use Renesans\WebDav\Exceptions\BadRequestException;
use Renesans\WebDav\Internal\HttpSupport;
use Renesans\WebDav\Lock;

final class HttpSupportTest extends TestCase
{
    #[Test]
    public function hrefForEncodesUnsafeSegmentsAndJoinsBasePath(): void
    {
        $this->assertSame('/tree/file.txt', HttpSupport::hrefFor('/tree/file.txt', ''));
        $this->assertSame('/dav/tree/file.txt', HttpSupport::hrefFor('/tree/file.txt', '/dav'));
        $this->assertSame('/dav', HttpSupport::hrefFor('/', '/dav'));
        $this->assertSame('/files/a%20b/c%23d.txt', HttpSupport::hrefFor('/files/a b/c#d.txt', ''));
        $this->assertSame('/dav/files/a%20b.txt', HttpSupport::hrefFor('/files/a b.txt', '/dav/'));
    }

    #[Test]
    public function formatHttpDateHandlesUtcOffsetAndOtherTimezonesConsistently(): void
    {
        $utc = new DateTimeImmutable('@1700000000');
        $offset = new DateTimeImmutable('2023-11-14 22:13:20', new DateTimeZone('+03:00'));
        $this->assertSame('Tue, 14 Nov 2023 22:13:20 GMT', HttpSupport::formatHttpDate($utc));
        $this->assertSame('Tue, 14 Nov 2023 22:13:20 GMT', HttpSupport::formatHttpDate($utc));
        $this->assertSame('Tue, 14 Nov 2023 19:13:20 GMT', HttpSupport::formatHttpDate($offset));
    }

    #[Test]
    public function parseDepthHandlesCaseInsensitiveAndDefaultValues(): void
    {
        $this->assertSame(Lock::DEPTH_INFINITY, HttpSupport::parseDepth($this->request('PROPFIND'), Lock::DEPTH_INFINITY, true));
        $this->assertSame(
            Lock::DEPTH_INFINITY,
            HttpSupport::parseDepth($this->request('PROPFIND', ['Depth' => 'INFINITY']), Lock::DEPTH_INFINITY, true),
        );
        $this->assertSame(1, HttpSupport::parseDepth($this->request('PROPFIND', ['Depth' => ' 1 ']), 0, true));
        $this->assertSame(0, HttpSupport::parseDepth($this->request('PROPFIND', ['Depth' => '0']), -1, true));
    }

    #[Test]
    public function parseDepthRejectsOneWhenNotAllowedAndUnknownValues(): void
    {
        try {
            HttpSupport::parseDepth($this->request('COPY', ['Depth' => '1']), Lock::DEPTH_INFINITY, false);
            self::fail('Depth 1 must be rejected for COPY');
        } catch (BadRequestException) {
        }

        $this->expectException(BadRequestException::class);
        HttpSupport::parseDepth($this->request('PROPFIND', ['Depth' => '2']), 0, true);
    }

    #[Test]
    public function parseOverwriteAndTimeoutFastPathsHandleMissingHeaders(): void
    {
        $request = $this->request('PUT');
        $this->assertTrue(HttpSupport::parseOverwrite($request));
        $this->assertNull(HttpSupport::parseTimeout($request, 86400));
    }

    #[Test]
    public function parseDestinationSupportsPathAndAbsoluteUriForms(): void
    {
        $this->assertSame('/tree/copy.txt', HttpSupport::parseDestination(
            $this->request('COPY', ['Host' => 'example.com', 'Destination' => '/tree/copy.txt']),
            '',
        ));
        $this->assertSame('/tree/copy.txt', HttpSupport::parseDestination(
            $this->request('COPY', ['Host' => 'example.com', 'Destination' => 'http://example.com/tree/copy.txt']),
            '',
        ));
        $this->assertSame('/copy.txt', HttpSupport::parseDestination(
            $this->request('COPY', ['Host' => 'example.com', 'Destination' => '/dav/copy.txt']),
            '/dav',
        ));
    }

    #[Test]
    public function parseDestinationRejectsMissingAndCrossHost(): void
    {
        try {
            HttpSupport::parseDestination($this->request('COPY'), '');
            self::fail('Missing destination must be rejected');
        } catch (BadRequestException) {
        }

        $this->expectException(\Renesans\WebDav\DavException::class);
        HttpSupport::parseDestination(
            new ServerRequest(
                'COPY',
                new Uri('http://example.com/tree'),
                ['Host' => 'example.com', 'Destination' => 'http://other.example/tree/copy.txt'],
                '',
            ),
            '',
        );
    }

    #[Test]
    public function relativeAndJoinRelativePathHandleNormalizedInputs(): void
    {
        $this->assertSame('', HttpSupport::relativePath('/a/b', '/a/b'));
        $this->assertSame('b/c', HttpSupport::relativePath('/a/b/c', '/a'));
        $this->assertSame('a/b', HttpSupport::relativePath('/a/b', '/'));
        $this->assertSame('/d/a/b', HttpSupport::joinRelativePath('/d/', 'a/b'));
        $this->assertSame('/d', HttpSupport::joinRelativePath('/d/', ''));
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $method, array $headers = []): ServerRequest
    {
        return new ServerRequest($method, new Uri('/tree'), ['Host' => 'example.com'] + $headers, '');
    }
}
