<?php

declare(strict_types=1);

namespace Renesans\Http;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Compression\AcceptEncoding;
use Renesans\Http\Internal\RangeStream;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;

final class StaticFileHandler implements RequestHandlerInterface
{
    private const MIME_TYPES = [
        'html' => 'text/html',
        'htm' => 'text/html',
        'css' => 'text/css',
        'js' => 'text/javascript',
        'mjs' => 'text/javascript',
        'json' => 'application/json',
        'map' => 'application/json',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        'xml' => 'application/xml',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'wasm' => 'application/wasm',
        'pdf' => 'application/pdf',
        'zip' => 'application/zip',
        'gz' => 'application/gzip',
        'tar' => 'application/x-tar',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
    ];

    private const PRECOMPRESSED_EXTENSIONS = [
        'br' => '.br',
        'zstd' => '.zst',
        'gzip' => '.gz',
    ];

    private readonly string $rootDirectory;

    private readonly ?RequestHandlerInterface $fallback;

    private readonly string $indexFile;

    private readonly StaticFileHandlerOptions $options;

    /** @var array<int, string> */
    private array $httpDateCache = [];

    public function __construct(
        string $rootDirectory,
        ?RequestHandlerInterface $fallback = null,
        string $indexFile = 'index.html',
        ?StaticFileHandlerOptions $options = null,
    ) {
        if ($rootDirectory === '' || !\is_dir($rootDirectory)) {
            throw new InvalidArgumentException('Root directory does not exist or is not a directory');
        }

        $real = \realpath($rootDirectory);

        if ($real === false) {
            throw new InvalidArgumentException('Unable to resolve root directory');
        }

        if ($indexFile === '' || \str_contains($indexFile, '/') || \str_contains($indexFile, '\\')) {
            throw new InvalidArgumentException('Index file must be a plain file name');
        }

        $this->rootDirectory = $real;
        $this->fallback = $fallback;
        $this->indexFile = $indexFile;
        $this->options = $options ?? new StaticFileHandlerOptions();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = \strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'HEAD') {
            if ($this->fallback !== null) {
                return $this->fallback->handle($request);
            }

            return new Response(
                405,
                \array_merge(
                    ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain'],
                    $this->errorCacheHeaders(),
                ),
                'Method Not Allowed',
            );
        }

        $rawPath = $request->getUri()->getPath();

        if ($rawPath === '') {
            $rawPath = '/';
        }

        $decoded = \str_contains($rawPath, '%') ? \rawurldecode($rawPath) : $rawPath;

        if (
            \str_contains($decoded, "\0")
            || \str_contains($decoded, '\\')
            || \str_starts_with($decoded, '//')
        ) {
            return $this->notFound();
        }

        if ($decoded[0] !== '/') {
            $decoded = '/' . $decoded;
        }

        $relative = $this->resolveRelativePath($decoded);

        if ($relative === null) {
            return $this->notFound();
        }

        $candidate = $relative === '' ? $this->rootDirectory : $this->joinRoot($relative);
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $real = @\realpath($candidate);

        if ($real === false) {
            return $this->missing($request);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $stat = @\stat($real);

        if ($stat === false) {
            return $this->missing($request);
        }

        if (((int) $stat['mode'] & 0o170000) === 0o040000) {
            $indexCandidate = \rtrim($real, '/') . '/' . $this->indexFile;
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $real = @\realpath($indexCandidate);

            if ($real === false) {
                return $this->missing($request);
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $stat = @\stat($real);

            if ($stat === false) {
                return $this->missing($request);
            }
        }

        if (!$this->isInsideRoot($real)) {
            return $this->notFound();
        }

        if (((int) $stat['mode'] & 0o170000) !== 0o100000 || !\is_readable($real)) {
            return $this->missing($request);
        }

        $resource = $this->openVerified($real, $stat);

        if ($resource === null) {
            return $this->missing($request);
        }

        $size = (int) $stat['size'];
        $mtime = (int) $stat['mtime'];
        $rangeValues = self::headerValues($request, 'range');
        $rangeHeader = $rangeValues === [] ? '' : \implode(', ', $rangeValues);

        if ($this->options->servePrecompressed && $rangeHeader === '') {
            $precompressed = $this->selectPrecompressed($request, $real, $mtime);

            if ($precompressed !== null) {
                \fclose($resource);

                return $this->servePrecompressed($request, $real, $precompressed);
            }
        }

        $etag = '"' . \dechex($mtime) . '-' . \dechex($size) . '"';
        $lastModified = $this->formatHttpDate($mtime);

        if ($this->isNotModified($request, $etag, $mtime)) {
            \fclose($resource);

            return $this->notModifiedResponse($etag, $lastModified);
        }

        $headers = [
            'Content-Type' => self::mimeType($real),
            'Cache-Control' => $this->options->cacheControlHeader(),
        ];

        if ($this->options->nosniff) {
            $headers['X-Content-Type-Options'] = 'nosniff';
        }

        if ($this->options->lastModified) {
            $headers['Last-Modified'] = $lastModified;
        }

        if ($this->options->etag) {
            $headers['ETag'] = $etag;
        }

        if ($this->options->varyAcceptEncoding) {
            $headers['Vary'] = 'Accept-Encoding';
        }

        $headers['Accept-Ranges'] = 'bytes';

        if ($rangeHeader !== '' && !\str_contains($rangeHeader, ',')) {
            $range = $this->parseRange(\trim($rangeHeader), $size);

            if ($range === null) {
                \fclose($resource);

                return new Response(
                    416,
                    \array_merge(
                        [
                            'Content-Range' => 'bytes */' . $size,
                            'Content-Type' => 'text/plain',
                        ],
                        $this->errorCacheHeaders(),
                    ),
                    'Range Not Satisfiable',
                );
            }

            [$start, $end] = $range;
            $length = $end - $start + 1;
            $headers['Content-Length'] = (string) $length;
            $headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;

            return new Response(
                206,
                $headers,
                new RangeStream($resource, $start, $length),
                '1.1',
            );
        }

        $headers['Content-Length'] = (string) $size;

        return new Response(200, $headers, new Stream($resource), '1.1');
    }

    /**
     * @param array<int|string, mixed> $stat
     * @return resource|null
     */
    private function openVerified(string $path, array $stat): mixed
    {
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $resource = @\fopen($path, 'rb');

        if ($resource === false) {
            return null;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $opened = @\fstat($resource);

        if ($opened === false) {
            \fclose($resource);

            return null;
        }

        if (
            ((int) $opened['mode'] & 0o170000) !== 0o100000
            || (int) $opened['size'] !== (int) $stat['size']
            || (int) $opened['mtime'] !== (int) $stat['mtime']
            || (int) $opened['ino'] !== (int) $stat['ino']
            || (int) $opened['dev'] !== (int) $stat['dev']
        ) {
            \fclose($resource);

            return null;
        }

        return $resource;
    }

    /**
     * @return array{path: string, token: string, size: int, mtime: int, inode: int, dev: int}|null
     */
    private function selectPrecompressed(ServerRequestInterface $request, string $real, int $originalMtime): ?array
    {
        $acceptEncoding = self::headerValues($request, 'accept-encoding');

        if ($acceptEncoding === []) {
            return null;
        }

        $candidates = [];

        foreach ($this->options->precompressedEncodings as $token) {
            $extension = self::PRECOMPRESSED_EXTENSIONS[$token] ?? null;

            if ($extension === null) {
                continue;
            }

            $sidecar = $real . $extension;

            if (!\is_file($sidecar) || !\is_readable($sidecar)) {
                continue;
            }

            $resolved = \realpath($sidecar);

            if ($resolved === false || !$this->isInsideRoot($resolved)) {
                continue;
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $stat = @\stat($resolved);

            if ($stat === false) {
                continue;
            }

            $sidecarMtime = (int) $stat['mtime'];

            if ($sidecarMtime < $originalMtime) {
                continue;
            }

            $candidates[$token] = [
                'path' => $resolved,
                'token' => $token,
                'size' => (int) $stat['size'],
                'mtime' => $sidecarMtime,
                'inode' => (int) $stat['ino'],
                'dev' => (int) $stat['dev'],
            ];
        }

        if ($candidates === []) {
            return null;
        }

        $availableTokens = [];

        foreach ($candidates as $token => $candidate) {
            $availableTokens[] = (string) $token;
        }

        $selected = AcceptEncoding::negotiateTokens(
            $acceptEncoding,
            $availableTokens,
            $this->options->precompressedEncodings,
        );

        if ($selected === null) {
            return null;
        }

        return $candidates[$selected] ?? null;
    }

    /**
     * @param array{path: string, token: string, size: int, mtime: int, inode: int, dev: int} $precompressed
     */
    private function servePrecompressed(ServerRequestInterface $request, string $real, array $precompressed): ResponseInterface
    {
        $mtime = $precompressed['mtime'];
        $size = $precompressed['size'];
        $etag = '"' . \dechex($mtime) . '-' . \dechex($size) . '-' . $precompressed['token'] . '"';
        $lastModified = $this->formatHttpDate($mtime);

        if ($this->isNotModified($request, $etag, $mtime)) {
            return $this->notModifiedResponse($etag, $lastModified, $precompressed['token']);
        }

        $resource = $this->openVerified($precompressed['path'], [
            'mode' => 0o100000,
            'size' => $size,
            'mtime' => $mtime,
            'ino' => $precompressed['inode'],
            'dev' => $precompressed['dev'],
        ]);

        if ($resource === null) {
            return $this->missing($request);
        }

        $headers = [
            'Content-Type' => self::mimeType($real),
            'Content-Encoding' => $precompressed['token'],
            'Content-Length' => (string) $size,
            'Cache-Control' => $this->options->cacheControlHeader(),
        ];

        if ($this->options->nosniff) {
            $headers['X-Content-Type-Options'] = 'nosniff';
        }

        if ($this->options->lastModified) {
            $headers['Last-Modified'] = $lastModified;
        }

        if ($this->options->etag) {
            $headers['ETag'] = $etag;
        }

        if ($this->options->varyAcceptEncoding) {
            $headers['Vary'] = 'Accept-Encoding';
        }

        return new Response(200, $headers, new Stream($resource), '1.1');
    }

    private function notModifiedResponse(string $etag, string $lastModified, ?string $contentEncoding = null): Response
    {
        $headers = [
            'Cache-Control' => $this->options->cacheControlHeader(),
        ];

        if ($this->options->etag) {
            $headers['ETag'] = $etag;
        }

        if ($this->options->lastModified) {
            $headers['Last-Modified'] = $lastModified;
        }

        if ($this->options->varyAcceptEncoding) {
            $headers['Vary'] = 'Accept-Encoding';
        }

        if ($contentEncoding !== null) {
            $headers['Content-Encoding'] = $contentEncoding;
        }

        if ($this->options->nosniff) {
            $headers['X-Content-Type-Options'] = 'nosniff';
        }

        return new Response(304, $headers, '', '1.1');
    }

    private function resolveRelativePath(string $decoded): ?string
    {
        if ($decoded === '/') {
            return '';
        }

        if (
            !\str_contains($decoded, '//')
            && !\str_contains($decoded, '/./')
            && !\str_ends_with($decoded, '/.')
            && !\str_contains($decoded, '/../')
            && !\str_ends_with($decoded, '/..')
        ) {
            return \substr($decoded, 1);
        }

        $segments = [];

        foreach (\explode('/', $decoded) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                return null;
            }

            $segments[] = $segment;
        }

        return \implode('/', $segments);
    }

    private function formatHttpDate(int $mtime): string
    {
        $cached = $this->httpDateCache[$mtime] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $formatted = \gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

        if (\count($this->httpDateCache) >= 1024) {
            $this->httpDateCache = [];
        }

        $this->httpDateCache[$mtime] = $formatted;

        return $formatted;
    }

    private function joinRoot(string $relative): string
    {
        if ($this->rootDirectory === '/') {
            return '/' . $relative;
        }

        return $this->rootDirectory . '/' . $relative;
    }

    private function isInsideRoot(string $real): bool
    {
        if ($this->rootDirectory === '/') {
            return \str_starts_with($real, '/');
        }

        return \str_starts_with($real, $this->rootDirectory . '/');
    }

    private function isNotModified(ServerRequestInterface $request, string $etag, int $mtime): bool
    {
        if (!$this->options->conditionalRequests) {
            return false;
        }

        if ($this->options->etag) {
            $ifNoneMatch = self::headerValues($request, 'if-none-match');

            if ($ifNoneMatch !== []) {
                foreach ($ifNoneMatch as $line) {
                    foreach (\explode(',', $line) as $candidate) {
                        $tag = \trim($candidate);

                        if ($tag === '*') {
                            return true;
                        }

                        if (self::etagsMatch($tag, $etag)) {
                            return true;
                        }
                    }
                }

                return false;
            }
        }

        if (!$this->options->lastModified) {
            return false;
        }

        $ifModifiedSinceValues = self::headerValues($request, 'if-modified-since');

        if ($ifModifiedSinceValues === []) {
            return false;
        }

        $ifModifiedSince = \implode(', ', $ifModifiedSinceValues);
        $timestamp = \strtotime($ifModifiedSince);

        return $timestamp !== false && $mtime <= $timestamp;
    }

    /**
     * @return list<string>
     */
    private static function headerValues(ServerRequestInterface $request, string $name): array
    {
        if ($request instanceof \Renesans\Http\Message\ServerRequest) {
            $headerMap = $request->getHeaderMap();

            return $headerMap[$name]['values'] ?? [];
        }

        /** @var list<string> $values */
        $values = $request->getHeader($name);

        return $values;
    }

    private static function etagsMatch(string $left, string $right): bool
    {
        if (\str_starts_with($left, 'W/')) {
            $left = \substr($left, 2);
        }

        if (\str_starts_with($right, 'W/')) {
            $right = \substr($right, 2);
        }

        return $left === $right;
    }

    /**
     * @return array{int, int}|null
     */
    private function parseRange(string $range, int $size): ?array
    {
        if (\preg_match('/^bytes=(\d*)-(\d*)$/iD', $range, $matches) !== 1) {
            return null;
        }

        $startDigits = $matches[1];
        $endDigits = $matches[2];

        if ($startDigits === '' && $endDigits === '') {
            return null;
        }

        if ($size <= 0) {
            return null;
        }

        if ($startDigits === '') {
            $suffix = self::parseDigits($endDigits);

            if ($suffix <= 0) {
                return null;
            }

            $length = \min($suffix, $size);

            return [$size - $length, $size - 1];
        }

        $start = self::parseDigits($startDigits);

        if ($start >= $size) {
            return null;
        }

        if ($endDigits === '') {
            return [$start, $size - 1];
        }

        $end = self::parseDigits($endDigits);

        if ($end < $start) {
            return null;
        }

        return [$start, \min($end, $size - 1)];
    }

    private static function parseDigits(string $digits): int
    {
        $trimmed = \ltrim($digits, '0');

        if ($trimmed === '') {
            return 0;
        }

        if (\strlen($trimmed) > 18) {
            return \PHP_INT_MAX;
        }

        return (int) $trimmed;
    }

    private static function mimeType(string $path): string
    {
        $dot = \strrpos($path, '.');

        if ($dot === false) {
            return 'application/octet-stream';
        }

        $slash = \strrpos($path, '/');

        if ($slash !== false && $dot < $slash) {
            return 'application/octet-stream';
        }

        $extension = \strtolower(\substr($path, $dot + 1));

        return self::MIME_TYPES[$extension] ?? 'application/octet-stream';
    }

    /**
     * @return array<string, string>
     */
    private function errorCacheHeaders(): array
    {
        if ($this->options->errorCacheControl === '') {
            return [];
        }

        return ['Cache-Control' => $this->options->errorCacheControl];
    }

    private function missing(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->fallback !== null) {
            return $this->fallback->handle($request);
        }

        return $this->notFound();
    }

    private function notFound(): ResponseInterface
    {
        return new Response(
            404,
            \array_merge(['Content-Type' => 'text/plain'], $this->errorCacheHeaders()),
            'Not Found',
        );
    }
}
