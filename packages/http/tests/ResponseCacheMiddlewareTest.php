<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Cache\ResponseCacheMiddleware;
use Renesans\Http\Cache\ResponseCacheOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\StreamingBody;

require_once __DIR__ . '/HttpTestCase.php';

final class ResponseCacheMiddlewareTest extends HttpTestCase
{
    /**
     * @param callable(ServerRequestInterface): ResponseInterface $callback
     */
    private function handler(callable $callback, int &$calls): RequestHandlerInterface
    {
        return new class ($callback, $calls) implements RequestHandlerInterface {
            /**
             * @param callable(ServerRequestInterface): ResponseInterface $callback
             */
            public function __construct(
                private readonly mixed $callback,
                private int &$calls,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->calls++;

                /** @var callable(ServerRequestInterface): ResponseInterface $callback */
                $callback = $this->callback;

                return $callback($request);
            }
        };
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private function request(string $method, string $uri, array $headers = []): ServerRequestInterface
    {
        return new ServerRequest($method, $uri, $headers);
    }

    #[Test]
    public function missThenHitReturnsFreshResponse(): void
    {
        $calls = 0;
        $middleware = new ResponseCacheMiddleware();
        $handler = $this->handler(static fn (): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain', 'Cache-Control' => 'max-age=30'],
            'cached-body',
        ), $calls);

        $first = $middleware->process($this->request('GET', 'http://localhost/data'), $handler);
        $second = $middleware->process($this->request('GET', 'http://localhost/data'), $handler);

        $this->assertSame(1, $calls);
        $this->assertSame('MISS', $first->getHeaderLine('X-Cache'));
        $this->assertSame('HIT', $second->getHeaderLine('X-Cache'));
        $this->assertSame('cached-body', (string) $first->getBody());
        $this->assertSame('cached-body', (string) $second->getBody());
        $this->assertNotSame($first->getBody(), $second->getBody());

        $stats = $middleware->getStats();
        $this->assertSame(1, $stats['hits']);
        $this->assertSame(1, $stats['misses']);
        $this->assertSame(1, $stats['stores']);
        $this->assertSame(1, $stats['entries']);
    }

    #[Test]
    public function entriesExpireAfterTtl(): void
    {
        $calls = 0;
        $middleware = new ResponseCacheMiddleware(new ResponseCacheOptions(defaultTtl: 0.02));
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200, ['Cache-Control' => 'public'], 'value'), $calls);

        $middleware->process($this->request('GET', 'http://localhost/ttl'), $handler);
        $middleware->process($this->request('GET', 'http://localhost/ttl'), $handler);
        $this->assertSame(1, $calls);

        \usleep(40_000);

        $expired = $middleware->process($this->request('GET', 'http://localhost/ttl'), $handler);
        $this->assertSame('MISS', $expired->getHeaderLine('X-Cache'));
        $this->assertSame(2, $calls);
        $this->assertGreaterThanOrEqual(1, $middleware->getStats()['expired']);
    }

    #[Test]
    public function multiRepresentationBucketExpiresAndRebuilds(): void
    {
        $calls = 0;
        $middleware = new ResponseCacheMiddleware(new ResponseCacheOptions(defaultTtl: 0.02));
        $handler = $this->handler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Vary' => 'Accept-Encoding', 'Cache-Control' => 'public'],
            'encode:' . $request->getHeaderLine('Accept-Encoding'),
        ), $calls);

        $gzip = $middleware->process($this->request('GET', 'http://localhost/multi', ['Accept-Encoding' => 'gzip']), $handler);
        $br = $middleware->process($this->request('GET', 'http://localhost/multi', ['Accept-Encoding' => 'br']), $handler);
        $gzipHit = $middleware->process($this->request('GET', 'http://localhost/multi', ['Accept-Encoding' => 'gzip']), $handler);

        $this->assertSame('MISS', $gzip->getHeaderLine('X-Cache'));
        $this->assertSame('MISS', $br->getHeaderLine('X-Cache'));
        $this->assertSame('HIT', $gzipHit->getHeaderLine('X-Cache'));
        $this->assertSame('encode:gzip', (string) $gzipHit->getBody());
        $this->assertSame(2, $calls);

        \usleep(40_000);

        $fresh = $middleware->process($this->request('GET', 'http://localhost/multi', ['Accept-Encoding' => 'gzip']), $handler);
        $this->assertSame('MISS', $fresh->getHeaderLine('X-Cache'));
        $this->assertGreaterThanOrEqual(2, $middleware->getStats()['expired']);
        $this->assertSame(3, $calls);

        $freshHit = $middleware->process($this->request('GET', 'http://localhost/multi', ['Accept-Encoding' => 'gzip']), $handler);
        $this->assertSame('HIT', $freshHit->getHeaderLine('X-Cache'));
        $this->assertSame(3, $calls);
    }

    #[Test]
    public function cacheControlDirectivesAreRespected(): void
    {
        $calls = 0;
        $middleware = new ResponseCacheMiddleware(new ResponseCacheOptions(defaultTtl: 60));
        $handler = $this->handler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();
            $header = match ($path) {
                '/no-store' => 'no-store',
                '/private' => 'private, max-age=60',
                '/no-cache' => 'no-cache',
                '/zero' => 'max-age=0',
                default => 'max-age=60',
            };

            return new Response(200, ['Cache-Control' => $header], 'body:' . $path);
        }, $calls);

        foreach (['/no-store', '/private', '/no-cache', '/zero'] as $path) {
            $middleware->process($this->request('GET', 'http://localhost' . $path), $handler);
            $second = $middleware->process($this->request('GET', 'http://localhost' . $path), $handler);
            $this->assertSame('MISS', $second->getHeaderLine('X-Cache'), $path);
        }

        $this->assertSame(8, $calls);

        $maxAge = new ResponseCacheMiddleware(new ResponseCacheOptions(defaultTtl: 60));
        $maxAgeHandler = $this->handler(static fn (): ResponseInterface => new Response(
            200,
            ['Cache-Control' => 'max-age=30'],
            'max-age',
        ), $calls);
        $maxAge->process($this->request('GET', 'http://localhost/max'), $maxAgeHandler);
        $hit = $maxAge->process($this->request('GET', 'http://localhost/max'), $maxAgeHandler);
        $this->assertSame('HIT', $hit->getHeaderLine('X-Cache'));
    }

    #[Test]
    public function varyHeadersSeparateCachedRepresentations(): void
    {
        $calls = 0;
        $middleware = new ResponseCacheMiddleware();
        $handler = $this->handler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Vary' => 'Accept-Encoding, Accept-Language', 'Cache-Control' => 'public'],
            'encoding:' . $request->getHeaderLine('Accept-Encoding') . '|lang:' . $request->getHeaderLine('Accept-Language'),
        ), $calls);

        $gzip = $middleware->process($this->request('GET', 'http://localhost/vary', ['Accept-Encoding' => 'gzip', 'Accept-Language' => 'en']), $handler);
        $br = $middleware->process($this->request('GET', 'http://localhost/vary', ['Accept-Encoding' => 'br', 'Accept-Language' => 'en']), $handler);
        $gzipHit = $middleware->process($this->request('GET', 'http://localhost/vary', ['Accept-Encoding' => 'GZIP', 'Accept-Language' => 'en']), $handler);
        $languageMiss = $middleware->process($this->request('GET', 'http://localhost/vary', ['Accept-Encoding' => 'gzip', 'Accept-Language' => 'ru']), $handler);

        $this->assertSame(3, $calls);
        $this->assertSame('MISS', $gzip->getHeaderLine('X-Cache'));
        $this->assertSame('MISS', $br->getHeaderLine('X-Cache'));
        $this->assertSame('HIT', $gzipHit->getHeaderLine('X-Cache'));
        $this->assertSame('encoding:gzip|lang:en', (string) $gzipHit->getBody());
        $this->assertSame('MISS', $languageMiss->getHeaderLine('X-Cache'));
        $this->assertSame(3, $middleware->getEntryCount());
    }

    #[Test]
    public function authorizationAndCookieBypassIsConfigurable(): void
    {
        $calls = 0;
        $middleware = new ResponseCacheMiddleware();
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200, ['Cache-Control' => 'public'], 'secret'), $calls);

        $auth = $middleware->process($this->request('GET', 'http://localhost/a', ['Authorization' => 'Bearer token']), $handler);
        $auth2 = $middleware->process($this->request('GET', 'http://localhost/a', ['Authorization' => 'Bearer token']), $handler);
        $cookie = $middleware->process($this->request('GET', 'http://localhost/a', ['Cookie' => 'session=1']), $handler);
        $cookie2 = $middleware->process($this->request('GET', 'http://localhost/a', ['Cookie' => 'session=1']), $handler);

        $this->assertSame('BYPASS', $auth->getHeaderLine('X-Cache'));
        $this->assertSame('BYPASS', $auth2->getHeaderLine('X-Cache'));
        $this->assertSame('BYPASS', $cookie->getHeaderLine('X-Cache'));
        $this->assertSame('BYPASS', $cookie2->getHeaderLine('X-Cache'));
        $this->assertSame(4, $calls);

        $allowedCalls = 0;
        $allowed = new ResponseCacheMiddleware(new ResponseCacheOptions(
            bypassWithAuthorization: false,
            bypassWithCookie: false,
        ));
        $allowedHandler = $this->handler(static fn (): ResponseInterface => new Response(200, ['Cache-Control' => 'public'], 'allowed'), $allowedCalls);
        $allowed->process($this->request('GET', 'http://localhost/a', ['Authorization' => 'Bearer token']), $allowedHandler);
        $allowedHit = $allowed->process($this->request('GET', 'http://localhost/a', ['Authorization' => 'Bearer token']), $allowedHandler);
        $this->assertSame('HIT', $allowedHit->getHeaderLine('X-Cache'));
        $this->assertSame(1, $allowedCalls);
    }

    #[Test]
    public function limitsAndMethodsAreEnforced(): void
    {
        $calls = 0;
        $middleware = new ResponseCacheMiddleware(new ResponseCacheOptions(maxEntries: 2, maxBodyBytes: 10));
        $handler = $this->handler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/large') {
                return new Response(200, ['Cache-Control' => 'public'], '01234567890');
            }

            if ($path === '/stream') {
                $body = new StreamingBody(static function (): \Generator {
                    yield 'stream';
                });

                return new Response(200, ['Cache-Control' => 'public'], $body);
            }

            return new Response(200, ['Cache-Control' => 'public'], 'small');
        }, $calls);

        foreach (['/a', '/b', '/c', '/a'] as $path) {
            $middleware->process($this->request('GET', 'http://localhost' . $path), $handler);
        }

        $this->assertSame(4, $calls);
        $this->assertSame(2, $middleware->getEntryCount());
        $this->assertGreaterThanOrEqual(1, $middleware->getStats()['evictions']);
        $middleware->clear();
        $this->assertSame(0, $middleware->getEntryCount());

        $middleware->process($this->request('GET', 'http://localhost/large'), $handler);
        $largeSecond = $middleware->process($this->request('GET', 'http://localhost/large'), $handler);
        $this->assertSame('MISS', $largeSecond->getHeaderLine('X-Cache'));
        $this->assertSame('01234567890', (string) $largeSecond->getBody());

        $middleware->process($this->request('GET', 'http://localhost/stream'), $handler);
        $streamSecond = $middleware->process($this->request('GET', 'http://localhost/stream'), $handler);
        $this->assertSame('MISS', $streamSecond->getHeaderLine('X-Cache'));

        $postCalls = 0;
        $postMiddleware = new ResponseCacheMiddleware();
        $postHandler = $this->handler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Cache-Control' => 'public'],
            $request->getMethod(),
        ), $postCalls);
        $post = $postMiddleware->process($this->request('POST', 'http://localhost/post'), $postHandler);
        $this->assertSame('BYPASS', $post->getHeaderLine('X-Cache'));
        $post2 = $postMiddleware->process($this->request('POST', 'http://localhost/post'), $postHandler);
        $this->assertSame('BYPASS', $post2->getHeaderLine('X-Cache'));
        $this->assertSame(2, $postCalls);

        $methodCalls = 0;
        $methodMiddleware = new ResponseCacheMiddleware(new ResponseCacheOptions(cacheableMethods: ['GET', 'POST']));
        $methodHandler = $this->handler(static fn (): ResponseInterface => new Response(200, ['Cache-Control' => 'public'], 'post-ok'), $methodCalls);
        $methodMiddleware->process($this->request('POST', 'http://localhost/p'), $methodHandler);
        $methodHit = $methodMiddleware->process($this->request('POST', 'http://localhost/p'), $methodHandler);
        $this->assertSame('HIT', $methodHit->getHeaderLine('X-Cache'));
        $this->assertSame(1, $methodCalls);
    }

    #[Test]
    public function invalidationAndHeadAndStatusesWork(): void
    {
        $calls = 0;
        $middleware = new ResponseCacheMiddleware();
        $handler = $this->handler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/not-modified') {
                return new Response(304, ['ETag' => '"x"']);
            }

            return new Response(200, ['Cache-Control' => 'public'], $request->getMethod() . ':' . $request->getUri()->getQuery());
        }, $calls);

        $middleware->process($this->request('GET', 'http://localhost/item?x=1'), $handler);
        $middleware->process($this->request('GET', 'http://localhost/item?x=2'), $handler);
        $middleware->process($this->request('GET', 'http://localhost/other'), $handler);

        $removed = $middleware->invalidate('/item');
        $this->assertSame(2, $removed);
        $afterInvalidate = $middleware->process($this->request('GET', 'http://localhost/item?x=1'), $handler);
        $this->assertSame('MISS', $afterInvalidate->getHeaderLine('X-Cache'));

        $head = $middleware->process($this->request('HEAD', 'http://localhost/head'), $handler);
        $headHit = $middleware->process($this->request('HEAD', 'http://localhost/head'), $handler);
        $this->assertSame('MISS', $head->getHeaderLine('X-Cache'));
        $this->assertSame('HIT', $headHit->getHeaderLine('X-Cache'));

        $notModified = $middleware->process($this->request('GET', 'http://localhost/not-modified'), $handler);
        $notModified2 = $middleware->process($this->request('GET', 'http://localhost/not-modified'), $handler);
        $this->assertSame(304, $notModified->getStatusCode());
        $this->assertSame('MISS', $notModified2->getHeaderLine('X-Cache'));

        $noHeaderCalls = 0;
        $noHeader = new ResponseCacheMiddleware(new ResponseCacheOptions(addXCacheHeader: false));
        $noHeaderHandler = $this->handler(static fn (): ResponseInterface => new Response(200, ['Cache-Control' => 'public'], 'ok'), $noHeaderCalls);
        $response = $noHeader->process($this->request('GET', 'http://localhost/x'), $noHeaderHandler);
        $this->assertFalse($response->hasHeader('X-Cache'));
    }

    #[Test]
    public function setCookieAndExplicitCacheabilityAreRespected(): void
    {
        $calls = 0;
        $ignored = 0;
        $middleware = new ResponseCacheMiddleware(new ResponseCacheOptions());
        $handler = $this->handler(static function (ServerRequestInterface $request) use (&$calls): ResponseInterface {
            $calls++;

            return new Response(200, [
                'Content-Type' => 'text/plain',
                'Cache-Control' => 'public, max-age=60',
                'Set-Cookie' => 'session=' . $calls . '; Path=/',
            ], 'session-response-' . $calls);
        }, $ignored);

        $first = $middleware->process($this->request('GET', 'http://localhost/session'), $handler);
        $second = $middleware->process($this->request('GET', 'http://localhost/session'), $handler);

        $this->assertSame('MISS', $first->getHeaderLine('X-Cache'));
        $this->assertSame('MISS', $second->getHeaderLine('X-Cache'));
        $this->assertSame('session=1; Path=/', $first->getHeaderLine('Set-Cookie'));
        $this->assertSame('session=2; Path=/', $second->getHeaderLine('Set-Cookie'));
        $this->assertSame('session-response-2', (string) $second->getBody());
        $this->assertSame(2, $calls);

        $untaggedCalls = 0;
        $untagged = new ResponseCacheMiddleware();
        $untaggedHandler = $this->handler(
            static fn (): ResponseInterface => new Response(200, [], 'untagged'),
            $untaggedCalls,
        );
        $untaggedFirst = $untagged->process($this->request('GET', 'http://localhost/untagged'), $untaggedHandler);
        $untaggedSecond = $untagged->process($this->request('GET', 'http://localhost/untagged'), $untaggedHandler);
        $this->assertSame('MISS', $untaggedFirst->getHeaderLine('X-Cache'));
        $this->assertSame('MISS', $untaggedSecond->getHeaderLine('X-Cache'));
        $this->assertSame(2, $untaggedCalls);

        $legacy = new ResponseCacheMiddleware(new ResponseCacheOptions(requireExplicitCacheability: false));
        $legacyFirst = $legacy->process($this->request('GET', 'http://localhost/legacy'), $untaggedHandler);
        $legacySecond = $legacy->process($this->request('GET', 'http://localhost/legacy'), $untaggedHandler);
        $this->assertSame('MISS', $legacyFirst->getHeaderLine('X-Cache'));
        $this->assertSame('HIT', $legacySecond->getHeaderLine('X-Cache'));
    }

    #[Test]
    public function hostHeaderParticipatesInCacheKey(): void
    {
        $calls = 0;
        $middleware = new ResponseCacheMiddleware(new ResponseCacheOptions());
        $handler = $this->handler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Cache-Control' => 'public, max-age=60'],
            'host:' . $request->getHeaderLine('Host'),
        ), $calls);

        $tenantB = $middleware->process(
            $this->request('GET', 'http://tenant-a.example/path', ['Host' => 'tenant-b.example']),
            $handler,
        );
        $tenantA = $middleware->process(
            $this->request('GET', 'http://tenant-a.example/path', ['Host' => 'tenant-a.example']),
            $handler,
        );
        $tenantBHit = $middleware->process(
            $this->request('GET', 'http://tenant-a.example/path', ['Host' => 'tenant-b.example']),
            $handler,
        );

        $this->assertSame('host:tenant-b.example', (string) $tenantB->getBody());
        $this->assertSame('host:tenant-a.example', (string) $tenantA->getBody());
        $this->assertSame('HIT', $tenantBHit->getHeaderLine('X-Cache'));
        $this->assertSame('host:tenant-b.example', (string) $tenantBHit->getBody());
        $this->assertSame(2, $calls);
    }

    #[Test]
    public function lyingBodySizeDoesNotLeaveResponseBodyConsumed(): void
    {
        $middleware = new ResponseCacheMiddleware(new ResponseCacheOptions(
            maxEntries: 4,
            maxBodyBytes: 5,
        ));
        $calls = 0;
        $body = 'this-is-much-longer-than-five';
        $handler = $this->handler(static fn (): ResponseInterface => new Response(
            200,
            ['Cache-Control' => 'public, max-age=60'],
            new FakeSizeStream($body, 3),
        ), $calls);

        $response = $middleware->process($this->request('GET', 'http://localhost/lying'), $handler);
        $this->assertSame('MISS', $response->getHeaderLine('X-Cache'));
        $this->assertSame($body, (string) $response->getBody());
        $second = $middleware->process($this->request('GET', 'http://localhost/lying'), $handler);
        $this->assertSame('MISS', $second->getHeaderLine('X-Cache'));
        $this->assertSame($body, (string) $second->getBody());
        $this->assertSame(2, $calls);
    }

    #[Test]
    public function middlewareIntegratesWithHttpServer(): void
    {
        $server = $this->startHttpServer();
        $cache = new ResponseCacheMiddleware(new ResponseCacheOptions(defaultTtl: 30));
        $server->use($cache);
        $calls = 0;
        $server->setHandler(static function () use (&$calls): ResponseInterface {
            $calls++;

            return new Response(200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'max-age=30'], \str_repeat('server-body', 200));
        });

        $this->inCoroutine(function () use ($server): void {
            $first = $this->httpRequest($server, 'GET', '/cached', ['Accept-Encoding' => 'gzip']);
            $second = $this->httpRequest($server, 'GET', '/cached', ['Accept-Encoding' => 'br']);
            $third = $this->httpRequest($server, 'GET', '/cached', ['Accept-Encoding' => 'gzip']);

            $this->assertSame('MISS', $first->getHeader('X-Cache'));
            $this->assertSame('gzip', $first->getHeader('Content-Encoding'));
            $this->assertSame('HIT', $second->getHeader('X-Cache'));
            $this->assertSame('br', $second->getHeader('Content-Encoding'));
            $this->assertSame('HIT', $third->getHeader('X-Cache'));
            $this->assertSame(\gzdecode($first->body), \brotli_uncompress($second->body));
            $this->assertSame(\str_repeat('server-body', 200), \gzdecode($third->body));
        });

        $this->assertSame(1, $calls);
    }
}

final class FakeSizeStream implements \Psr\Http\Message\StreamInterface
{
    private int $position = 0;

    private bool $closed = false;

    public function __construct(
        private readonly string $content,
        private readonly int $reportedSize,
    ) {
    }

    public function __toString(): string
    {
        return $this->content;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function detach()
    {
        $this->close();

        return null;
    }

    public function getSize(): int
    {
        return $this->reportedSize;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= \strlen($this->content);
    }

    public function isSeekable(): bool
    {
        return true;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        $this->position = match ($whence) {
            \SEEK_SET => $offset,
            \SEEK_CUR => $this->position + $offset,
            \SEEK_END => \strlen($this->content) + $offset,
            default => throw new \RuntimeException('Invalid seek whence'),
        };
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('Not writable');
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function read(int $length): string
    {
        $chunk = \substr($this->content, $this->position, $length);
        $this->position += \strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $chunk = \substr($this->content, $this->position);
        $this->position = \strlen($this->content);

        return $chunk;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
