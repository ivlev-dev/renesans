<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\StaticFileHandler;
use Renesans\Http\StaticFileHandlerOptions;

require_once __DIR__ . '/HttpTestCase.php';

final class StaticFileHandlerTest extends HttpTestCase
{
    private string $root;

    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();

        $base = \sys_get_temp_dir() . '/renesans-http-test-' . \bin2hex(\random_bytes(6));
        $this->root = $base . '/root';
        $this->outside = $base . '/outside';
        \mkdir($this->root . '/sub', 0777, true);
        \mkdir($this->root . '/empty', 0777, true);
        \mkdir($this->outside, 0777, true);

        \file_put_contents($this->root . '/index.html', '<h1>home</h1>');
        \file_put_contents($this->root . '/style.css', 'body{}');
        \file_put_contents($this->root . '/app.js', 'console.log(1);');
        \file_put_contents($this->root . '/data.json', '{"a":1}');
        \file_put_contents($this->root . '/unknown.bin', 'binary-data');
        \file_put_contents($this->root . '/empty.txt', '');
        \file_put_contents($this->root . '/sub/index.html', 'sub-index');
        \file_put_contents($this->root . '/sub/file.txt', 'abcdefghij');
        \file_put_contents($this->outside . '/secret.txt', 'secret');
        @\symlink($this->outside . '/secret.txt', $this->root . '/link-out');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $base = \dirname($this->root);
        $this->removeTree($base);
    }

    private function removeTree(string $path): void
    {
        if (\is_link($path) || \is_file($path)) {
            @\unlink($path);

            return;
        }

        if (!\is_dir($path)) {
            return;
        }

        foreach (\scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $this->removeTree($path . '/' . $entry);
        }

        @\rmdir($path);
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private function request(string $method, string $path, array $headers = []): ServerRequestInterface
    {
        return new ServerRequest($method, 'http://localhost' . $path, $headers);
    }

    private function handler(?RequestHandlerInterface $fallback = null): StaticFileHandler
    {
        return new StaticFileHandler($this->root, $fallback);
    }

    #[Test]
    public function servesFileWithMimeAndMetadataHeaders(): void
    {
        $response = $this->handler()->handle($this->request('GET', '/style.css'));
        $mtime = (int) \filemtime($this->root . '/style.css');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/css', $response->getHeaderLine('Content-Type'));
        $this->assertSame('6', $response->getHeaderLine('Content-Length'));
        $this->assertSame('bytes', $response->getHeaderLine('Accept-Ranges'));
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame(\gmdate('D, d M Y H:i:s', $mtime) . ' GMT', $response->getHeaderLine('Last-Modified'));
        $this->assertMatchesRegularExpression('/^"[0-9a-f]+-[0-9a-f]+"$/', $response->getHeaderLine('ETag'));
        $this->assertSame(\dechex($mtime) . '-' . \dechex(6), \trim($response->getHeaderLine('ETag'), '"'));
        $this->assertSame('body{}', (string) $response->getBody());

        $js = $this->handler()->handle($this->request('GET', '/app.js'));
        $this->assertSame('text/javascript', $js->getHeaderLine('Content-Type'));

        $json = $this->handler()->handle($this->request('GET', '/data.json'));
        $this->assertSame('application/json', $json->getHeaderLine('Content-Type'));

        $unknown = $this->handler()->handle($this->request('GET', '/unknown.bin'));
        $this->assertSame('application/octet-stream', $unknown->getHeaderLine('Content-Type'));

        $empty = $this->handler()->handle($this->request('GET', '/empty.txt'));
        $this->assertSame('0', $empty->getHeaderLine('Content-Length'));
        $this->assertSame('', (string) $empty->getBody());

        $withoutNosniff = new StaticFileHandler(
            $this->root,
            null,
            'index.html',
            new StaticFileHandlerOptions(nosniff: false),
        );
        $this->assertFalse($withoutNosniff->handle($this->request('GET', '/style.css'))->hasHeader('X-Content-Type-Options'));
    }

    #[Test]
    public function directoryServesIndexFile(): void
    {
        $home = $this->handler()->handle($this->request('GET', '/'));
        $this->assertSame(200, $home->getStatusCode());
        $this->assertSame('<h1>home</h1>', (string) $home->getBody());
        $this->assertSame('text/html', $home->getHeaderLine('Content-Type'));

        $sub = $this->handler()->handle($this->request('GET', '/sub'));
        $this->assertSame(200, $sub->getStatusCode());
        $this->assertSame('sub-index', (string) $sub->getBody());

        $subSlash = $this->handler()->handle($this->request('GET', '/sub/'));
        $this->assertSame('sub-index', (string) $subSlash->getBody());
    }

    #[Test]
    public function conditionalRequestsReturn304(): void
    {
        $first = $this->handler()->handle($this->request('GET', '/sub/file.txt'));
        $etag = $first->getHeaderLine('ETag');
        $lastModified = $first->getHeaderLine('Last-Modified');

        foreach ([$etag, '"other", ' . $etag, 'W/' . $etag, '*'] as $ifNoneMatch) {
            $response = $this->handler()->handle($this->request('GET', '/sub/file.txt', ['If-None-Match' => $ifNoneMatch]));
            $this->assertSame(304, $response->getStatusCode(), $ifNoneMatch);
            $this->assertSame($etag, $response->getHeaderLine('ETag'));
            $this->assertSame($lastModified, $response->getHeaderLine('Last-Modified'));
            $this->assertSame('', (string) $response->getBody());
        }

        $mismatch = $this->handler()->handle($this->request('GET', '/sub/file.txt', ['If-None-Match' => '"nope"']));
        $this->assertSame(200, $mismatch->getStatusCode());

        $notModified = $this->handler()->handle($this->request('GET', '/sub/file.txt', ['If-Modified-Since' => $lastModified]));
        $this->assertSame(304, $notModified->getStatusCode());

        $old = \gmdate('D, d M Y H:i:s', (int) \filemtime($this->root . '/sub/file.txt') - 10) . ' GMT';
        $modified = $this->handler()->handle($this->request('GET', '/sub/file.txt', ['If-Modified-Since' => $old]));
        $this->assertSame(200, $modified->getStatusCode());

        $invalid = $this->handler()->handle($this->request('GET', '/sub/file.txt', ['If-Modified-Since' => 'not-a-date']));
        $this->assertSame(200, $invalid->getStatusCode());

        $precedence = $this->handler()->handle($this->request('GET', '/sub/file.txt', [
            'If-None-Match' => '"nope"',
            'If-Modified-Since' => $lastModified,
        ]));
        $this->assertSame(200, $precedence->getStatusCode());
    }

    #[Test]
    public function rangeRequestsReturnPartialContent(): void
    {
        $cases = [
            'bytes=2-5' => ['bytes 2-5/10', '4', 'cdef'],
            'bytes=7-' => ['bytes 7-9/10', '3', 'hij'],
            'bytes=-3' => ['bytes 7-9/10', '3', 'hij'],
            'bytes=0-100' => ['bytes 0-9/10', '10', 'abcdefghij'],
        ];

        foreach ($cases as $range => [$contentRange, $length, $body]) {
            $response = $this->handler()->handle($this->request('GET', '/sub/file.txt', ['Range' => $range]));
            $this->assertSame(206, $response->getStatusCode(), $range);
            $this->assertSame($contentRange, $response->getHeaderLine('Content-Range'), $range);
            $this->assertSame($length, $response->getHeaderLine('Content-Length'), $range);
            $this->assertSame($body, (string) $response->getBody(), $range);
        }

        foreach (['bytes=20-30', 'bytes=5-2', 'bytes=abc', 'bytes=-0', 'items=0-1', 'bytes='] as $invalidRange) {
            $response = $this->handler()->handle($this->request('GET', '/sub/file.txt', ['Range' => $invalidRange]));
            $this->assertSame(416, $response->getStatusCode(), $invalidRange);
            $this->assertSame('bytes */10', $response->getHeaderLine('Content-Range'), $invalidRange);
        }

        $multiple = $this->handler()->handle($this->request('GET', '/sub/file.txt', ['Range' => 'bytes=0-1,3-4']));
        $this->assertSame(200, $multiple->getStatusCode());
        $this->assertSame('abcdefghij', (string) $multiple->getBody());
    }

    #[Test]
    public function traversalAndSymlinkEscapeReturn404(): void
    {
        $paths = [
            '/../secret.txt',
            '/sub/../../secret.txt',
            '/%2e%2e/secret.txt',
            '/%2e%2e%2fsecret.txt',
            '//etc/passwd',
            '/%2fetc/passwd',
            '/nul%00.txt',
            '/link-out',
        ];

        foreach ($paths as $path) {
            $response = $this->handler()->handle($this->request('GET', $path));
            $this->assertSame(404, $response->getStatusCode(), $path);
        }

        if (\is_link($this->root . '/link-out')) {
            $fallback = $this->handler(new class () implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200, [], 'fallback');
                }
            });
            $response = $fallback->handle($this->request('GET', '/link-out'));
            $this->assertSame(404, $response->getStatusCode());
            $this->assertSame('Not Found', (string) $response->getBody());
        }
    }

    #[Test]
    public function missingFilesUseFallbackOr404(): void
    {
        $missing = $this->handler()->handle($this->request('GET', '/missing.txt'));
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame('text/plain', $missing->getHeaderLine('Content-Type'));

        $emptyDir = $this->handler()->handle($this->request('GET', '/empty'));
        $this->assertSame(404, $emptyDir->getStatusCode());

        $fallback = $this->handler(new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, ['X-Fallback' => '1'], 'fallback-body');
            }
        });

        $missingWithFallback = $fallback->handle($this->request('GET', '/missing.txt'));
        $this->assertSame(200, $missingWithFallback->getStatusCode());
        $this->assertSame('fallback-body', (string) $missingWithFallback->getBody());

        $emptyDirWithFallback = $fallback->handle($this->request('GET', '/empty'));
        $this->assertSame('fallback-body', (string) $emptyDirWithFallback->getBody());
    }

    #[Test]
    public function nonGetMethodsReturn405OrDelegateToFallback(): void
    {
        $response = $this->handler()->handle($this->request('POST', '/style.css'));
        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET, HEAD', $response->getHeaderLine('Allow'));
        $this->assertSame('Method Not Allowed', (string) $response->getBody());

        $fallback = $this->handler(new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(201, [], 'delegated:' . $request->getMethod());
            }
        });
        $delegated = $fallback->handle($this->request('POST', '/style.css'));
        $this->assertSame(201, $delegated->getStatusCode());
        $this->assertSame('delegated:POST', (string) $delegated->getBody());
    }

    #[Test]
    public function invalidRootDirectoryIsRejected(): void
    {
        foreach ([$this->root . '/does-not-exist', $this->root . '/style.css'] as $root) {
            try {
                new StaticFileHandler($root);
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function worksOverHttpWithHeadAndRange(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler($this->handler());

        $this->inCoroutine(function () use ($server): void {
            $head = $this->httpRequest($server, 'HEAD', '/sub/file.txt');
            $this->assertSame(200, $head->status);
            $this->assertSame('10', $head->getHeader('Content-Length'));
            $this->assertSame('text/plain', $head->getHeader('Content-Type'));
            $this->assertSame('', $head->body);

            $range = $this->httpRequest($server, 'GET', '/sub/file.txt', ['Range' => 'bytes=2-5']);
            $this->assertSame(206, $range->status);
            $this->assertSame('4', $range->getHeader('Content-Length'));
            $this->assertSame('bytes 2-5/10', $range->getHeader('Content-Range'));
            $this->assertSame('cdef', $range->body);

            $notModified = $this->httpRequest($server, 'GET', '/sub/file.txt', ['If-None-Match' => '*']);
            $this->assertSame(304, $notModified->status);
            $this->assertSame('', $notModified->body);
        });
    }
}
