<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\StaticFileHandler;
use Renesans\Http\StaticFileHandlerOptions;

require_once __DIR__ . '/HttpTestCase.php';

final class StaticFileCachingTest extends HttpTestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $base = \sys_get_temp_dir() . '/renesans-http-cache-test-' . \bin2hex(\random_bytes(6));
        $this->root = $base . '/root';
        \mkdir($this->root, 0777, true);
        \file_put_contents($this->root . '/index.html', '<h1>home</h1>');
        \file_put_contents($this->root . '/app.js', \str_repeat('console.log("hello");', 300));
        \file_put_contents($this->root . '/style.css', 'body{}');
        \file_put_contents($this->root . '/data.txt', \str_repeat('abcdefghij', 600));
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if (\is_dir($this->root)) {
            foreach (\glob($this->root . '/*') ?: [] as $file) {
                if (\is_file($file)) {
                    @\unlink($file);
                }
            }

            @\rmdir($this->root);
            @\rmdir(\dirname($this->root));
        }
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private function request(string $method, string $path, array $headers = []): ServerRequestInterface
    {
        return new ServerRequest($method, 'http://localhost' . $path, $headers);
    }

    #[Test]
    public function defaultCacheControlAndConditionalHeadersAreReturned(): void
    {
        $handler = new StaticFileHandler($this->root);
        $response = $handler->handle($this->request('GET', '/style.css'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('public, max-age=3600', $response->getHeaderLine('Cache-Control'));
        $this->assertSame('Accept-Encoding', $response->getHeaderLine('Vary'));

        $etag = $response->getHeaderLine('ETag');
        $lastModified = $response->getHeaderLine('Last-Modified');

        $notModified = $handler->handle($this->request('GET', '/style.css', ['If-None-Match' => $etag]));
        $this->assertSame(304, $notModified->getStatusCode());
        $this->assertSame($etag, $notModified->getHeaderLine('ETag'));
        $this->assertSame($lastModified, $notModified->getHeaderLine('Last-Modified'));
        $this->assertSame('public, max-age=3600', $notModified->getHeaderLine('Cache-Control'));
        $this->assertSame('Accept-Encoding', $notModified->getHeaderLine('Vary'));
        $this->assertSame('', (string) $notModified->getBody());

        $byDate = $handler->handle($this->request('GET', '/style.css', ['If-Modified-Since' => $lastModified]));
        $this->assertSame(304, $byDate->getStatusCode());

        $missing = $handler->handle($this->request('GET', '/missing'));
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame('no-store', $missing->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function cacheControlOptionsAndConditionalTogglesAreConfigurable(): void
    {
        $options = new StaticFileHandlerOptions(
            maxAge: 31536000,
            private: true,
            immutable: true,
            staleWhileRevalidate: 60,
            extraCacheControl: ['must-revalidate'],
            etag: false,
            varyAcceptEncoding: false,
            errorCacheControl: 'no-store, no-cache',
        );

        $handler = new StaticFileHandler($this->root, null, 'index.html', $options);
        $response = $handler->handle($this->request('GET', '/style.css'));

        $this->assertSame(
            'private, max-age=31536000, immutable, stale-while-revalidate=60, must-revalidate',
            $response->getHeaderLine('Cache-Control'),
        );
        $this->assertFalse($response->hasHeader('ETag'));
        $this->assertFalse($response->hasHeader('Vary'));

        $lastModified = $response->getHeaderLine('Last-Modified');
        $notModified = $handler->handle($this->request('GET', '/style.css', [
            'If-None-Match' => '*',
            'If-Modified-Since' => $lastModified,
        ]));
        $this->assertSame(304, $notModified->getStatusCode());

        $noStoreHandler = new StaticFileHandler(
            $this->root,
            null,
            'index.html',
            new StaticFileHandlerOptions(noStore: true),
        );
        $this->assertSame('no-store', $noStoreHandler->handle($this->request('GET', '/style.css'))->getHeaderLine('Cache-Control'));

        $noCacheHandler = new StaticFileHandler(
            $this->root,
            null,
            'index.html',
            new StaticFileHandlerOptions(noCache: true),
        );
        $this->assertSame('no-cache', $noCacheHandler->handle($this->request('GET', '/style.css'))->getHeaderLine('Cache-Control'));

        $missing = $handler->handle($this->request('GET', '/missing'));
        $this->assertSame('no-store, no-cache', $missing->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function precompressedSidecarsAreServedWithCorrectHeaders(): void
    {
        $original = (string) \file_get_contents($this->root . '/index.html');
        \file_put_contents($this->root . '/index.html.br', \brotli_compress($original, 4));
        \file_put_contents($this->root . '/index.html.gz', \gzencode($original, 6));

        $handler = new StaticFileHandler($this->root);

        $identity = $handler->handle($this->request('GET', '/index.html'));
        $identityEtag = $identity->getHeaderLine('ETag');
        $this->assertFalse($identity->hasHeader('Content-Encoding'));

        $gzip = $handler->handle($this->request('GET', '/index.html', ['Accept-Encoding' => 'gzip']));
        $this->assertSame(200, $gzip->getStatusCode());
        $this->assertSame('gzip', $gzip->getHeaderLine('Content-Encoding'));
        $this->assertSame('text/html', $gzip->getHeaderLine('Content-Type'));
        $this->assertSame('Accept-Encoding', $gzip->getHeaderLine('Vary'));
        $this->assertSame((string) \filesize($this->root . '/index.html.gz'), $gzip->getHeaderLine('Content-Length'));
        $this->assertNotSame($identityEtag, $gzip->getHeaderLine('ETag'));
        $this->assertSame($original, \gzdecode((string) $gzip->getBody()));

        $br = $handler->handle($this->request('GET', '/index.html', ['Accept-Encoding' => 'gzip;q=0.5, br;q=1']));
        $this->assertSame('br', $br->getHeaderLine('Content-Encoding'));
        $this->assertSame($original, \brotli_uncompress((string) $br->getBody()));

        $brEtag = $br->getHeaderLine('ETag');
        $notModified = $handler->handle($this->request('GET', '/index.html', [
            'Accept-Encoding' => 'br',
            'If-None-Match' => $brEtag,
        ]));
        $this->assertSame(304, $notModified->getStatusCode());
        $this->assertSame($brEtag, $notModified->getHeaderLine('ETag'));
        $this->assertSame('br', $notModified->getHeaderLine('Content-Encoding'));
        $this->assertSame('Accept-Encoding', $notModified->getHeaderLine('Vary'));
        $this->assertSame('', (string) $notModified->getBody());

        $range = $handler->handle($this->request('GET', '/index.html', [
            'Accept-Encoding' => 'br',
            'Range' => 'bytes=0-3',
        ]));
        $this->assertSame(206, $range->getStatusCode());
        $this->assertFalse($range->hasHeader('Content-Encoding'));
        $this->assertSame('<h1>', (string) $range->getBody());

        $disabled = new StaticFileHandler(
            $this->root,
            null,
            'index.html',
            new StaticFileHandlerOptions(servePrecompressed: false),
        );
        $plain = $disabled->handle($this->request('GET', '/index.html', ['Accept-Encoding' => 'gzip']));
        $this->assertFalse($plain->hasHeader('Content-Encoding'));
        $this->assertSame($original, (string) $plain->getBody());
    }

    #[Test]
    public function staleSidecarIsIgnored(): void
    {
        $original = (string) \file_get_contents($this->root . '/index.html');
        \file_put_contents($this->root . '/index.html.gz', \gzencode($original));
        \touch($this->root . '/index.html.gz', \time() - 100);
        \touch($this->root . '/index.html', \time());

        $handler = new StaticFileHandler($this->root);
        $response = $handler->handle($this->request('GET', '/index.html', ['Accept-Encoding' => 'gzip']));
        $this->assertFalse($response->hasHeader('Content-Encoding'));
        $this->assertSame($original, (string) $response->getBody());
    }

    #[Test]
    public function staticFilesAreCompressedOnTheFlyWhenNoSidecarExists(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(new StaticFileHandler($this->root));

        $original = (string) \file_get_contents($this->root . '/data.txt');

        $this->inCoroutine(function () use ($server, $original): void {
            $response = $this->httpRequest($server, 'GET', '/data.txt', ['Accept-Encoding' => 'gzip']);
            $this->assertSame(200, $response->status);
            $this->assertSame('gzip', $response->getHeader('Content-Encoding'));
            $this->assertStringContainsString('Accept-Encoding', (string) $response->getHeader('Vary'));
            $decoded = \gzdecode($response->body);
            $this->assertSame($original, $decoded);
        });
    }
}
