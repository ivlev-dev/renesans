<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3;

use Closure;
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Filesystem\Exception\FileNotFoundException;
use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Exception\InvalidPathException;
use Renesans\Filesystem\Exception\S3Exception;
use Renesans\Filesystem\Exception\UnableToReadFileException;
use Renesans\Filesystem\Exception\UnableToWriteFileException;
use Renesans\Filesystem\FileMetadata;
use Renesans\Filesystem\FilesystemInterface;
use Renesans\Filesystem\Internal\Expiration;
use Renesans\Filesystem\PathNormalizer;
use Renesans\Filesystem\Visibility;
use Renesans\Http\Message\Request;

final class S3Filesystem implements FilesystemInterface
{
    private const MAX_PRESIGN_TTL = 604800;

    private const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    private readonly string $scheme;

    private readonly string $hostHeader;

    private readonly string $basePath;

    private readonly string $bucketBasePath;

    private readonly string $prefix;

    private readonly string $prefixWithSlash;

    private readonly ?string $publicBaseUrl;

    private readonly SigV4Signer $signer;

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param (callable(): int)|null $clock
     */
    public function __construct(
        private readonly S3Options $options,
        private readonly ClientInterface $client,
        ?callable $clock = null,
    ) {
        $endpoint = $options->resolvedEndpoint();
        $parts = parse_url($endpoint);

        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new InvalidConfigurationException('Invalid S3 endpoint: ' . $endpoint);
        }

        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidConfigurationException('S3 endpoint scheme must be http or https');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidConfigurationException('S3 endpoint must not contain credentials');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidConfigurationException('S3 endpoint must not contain a query string or fragment');
        }

        if ($scheme === 'http' && !$options->allowInsecureHttp && $options->useSsl) {
            throw new InvalidConfigurationException(
                'S3 endpoint must use HTTPS; set allowInsecureHttp=true explicitly for localhost/development',
            );
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $host = (string) $parts['host'];
        if (!$options->pathStyle) {
            $host = $options->bucket . '.' . $host;
        }

        $this->scheme = $scheme;
        $this->hostHeader = $host . ($port !== null && $port !== $defaultPort ? ':' . $port : '');

        $endpointPath = isset($parts['path']) ? trim((string) $parts['path'], '/') : '';
        $this->basePath = $endpointPath === '' ? '' : '/' . $endpointPath;
        $this->bucketBasePath = $options->pathStyle ? $this->basePath . '/' . $options->bucket : $this->basePath;
        $this->prefix = $options->normalizedPrefix();
        $this->prefixWithSlash = $this->prefix === '' ? '' : $this->prefix . '/';
        $this->publicBaseUrl = $options->publicBaseUrl === null ? null : rtrim($options->publicBaseUrl, '/');
        $this->signer = new SigV4Signer(
            $options->accessKey,
            $options->secretKey,
            $options->region,
            $options->sessionToken,
        );
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function read(string $path): StreamInterface
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $response = $this->send('GET', $this->rawPath($this->objectKey($normalized)), [], [], null);
        if ($response->getStatusCode() === 404) {
            throw new FileNotFoundException('File not found: ' . $path);
        }
        $this->assertSuccessful($response);

        return $response->getBody();
    }

    public function get(string $path): string
    {
        $stream = $this->read($path);
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $stream->getContents();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function put(string $path, string|StreamInterface $contents, array $options = []): void
    {
        $normalized = PathNormalizer::normalizeFile($path);

        if ($contents instanceof StreamInterface) {
            if (!$contents->isReadable()) {
                throw new UnableToWriteFileException('Stream is not readable');
            }
            if ($contents->isSeekable()) {
                $contents->rewind();
            }
            $body = $contents->getContents();
        } else {
            $body = $contents;
        }

        $headers = $this->buildObjectHeaders($options);
        $response = $this->send('PUT', $this->rawPath($this->objectKey($normalized)), [], $headers, $body);
        $this->assertSuccessful($response);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function writeStream(string $path, StreamInterface $stream, array $options = []): void
    {
        $this->put($path, $stream, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function putFile(string $path, string $sourcePath, array $options = []): void
    {
        if ($sourcePath === '' || !is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new FileNotFoundException('Source file not found: ' . $sourcePath);
        }

        $contents = @file_get_contents($sourcePath);
        if ($contents === false) {
            throw new UnableToReadFileException('Unable to read source file: ' . $sourcePath);
        }

        $this->put($path, $contents, $options);
    }

    public function exists(string $path): bool
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $response = $this->send('HEAD', $this->rawPath($this->objectKey($normalized)), [], [], null);
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return true;
        }

        if ($status === 404) {
            return false;
        }

        $this->throwS3Error($response);
    }

    public function missing(string $path): bool
    {
        return !$this->exists($path);
    }

    /**
     * @param string|list<string> $paths
     */
    public function delete(string|array $paths): bool
    {
        $list = is_string($paths) ? [$paths] : $paths;
        $result = true;

        foreach ($list as $path) {
            $normalized = PathNormalizer::normalizeFile($path);
            $response = $this->send('DELETE', $this->rawPath($this->objectKey($normalized)), [], [], null);
            $status = $response->getStatusCode();

            if ($status === 404) {
                $result = false;
                continue;
            }

            if ($status >= 200 && $status < 300) {
                continue;
            }

            $this->throwS3Error($response);
        }

        return $result;
    }

    public function deleteDirectory(string $directory): bool
    {
        $normalized = PathNormalizer::normalize($directory);
        if ($normalized === '') {
            throw new InvalidPathException('Directory must not be empty');
        }

        $keys = $this->listObjectKeys($this->objectKey($normalized) . '/');
        if ($keys === []) {
            return true;
        }

        $this->deleteObjects($keys);

        return true;
    }

    public function size(string $path): int
    {
        $response = $this->headObject($path);
        $header = $response->getHeaderLine('Content-Length');

        return $header === '' ? 0 : (int) $header;
    }

    public function lastModified(string $path): int
    {
        $response = $this->headObject($path);
        $header = $response->getHeaderLine('Last-Modified');
        $timestamp = $header === '' ? false : strtotime($header);
        if ($timestamp === false) {
            throw new S3Exception('Missing or invalid Last-Modified header', $response->getStatusCode());
        }

        return $timestamp;
    }

    public function mimeType(string $path): ?string
    {
        $response = $this->headObject($path);
        $header = $response->getHeaderLine('Content-Type');
        if ($header === '') {
            return null;
        }

        $mime = trim(explode(';', $header)[0]);

        return $mime === '' ? null : strtolower($mime);
    }

    public function url(string $path, ?int $ttl = null): string
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $key = $this->objectKey($normalized);

        if ($this->publicBaseUrl !== null) {
            return $this->publicBaseUrl . '/' . PathNormalizer::encodePath($key);
        }

        if ($ttl !== null) {
            return $this->temporaryUrl($normalized, $ttl);
        }

        $rawPath = $this->rawPath($key);

        return $this->scheme . '://' . $this->hostHeader . SigV4Signer::canonicalUri($rawPath);
    }

    public function temporaryUrl(string $path, DateTimeInterface|int $expires): string
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $now = $this->now();
        $expiresAt = Expiration::toTimestamp($expires, $now);
        $ttl = $expiresAt - $now;

        if ($ttl < 1 || $ttl > self::MAX_PRESIGN_TTL) {
            throw new InvalidConfigurationException('Presigned URL expiry must be between 1 second and 7 days');
        }

        $rawPath = $this->rawPath($this->objectKey($normalized));
        $query = $this->signer->presign('GET', $rawPath, [], ['host' => $this->hostHeader], $now, $ttl);

        return $this->scheme . '://' . $this->hostHeader . SigV4Signer::canonicalUri($rawPath) . '?' . $query;
    }

    public function listContents(string $directory = '', bool $recursive = false): iterable
    {
        $directoryNormalized = PathNormalizer::normalize($directory);
        $directoryKey = $directoryNormalized === '' ? '' : $this->objectKey($directoryNormalized);
        $listPrefix = $directoryKey === '' ? '' : $directoryKey . '/';
        $delimiter = $recursive ? null : '/';
        $token = null;
        $seen = [];
        $page = 0;

        do {
            $result = $this->fetchListPage($listPrefix, $delimiter, $token);

            foreach ($result['entries'] as $entry) {
                $key = $entry['key'];
                if ($key === $listPrefix) {
                    continue;
                }

                $isDirectory = str_ends_with($key, '/');
                $relative = $this->storagePathFromKey($key);
                if ($relative === null) {
                    continue;
                }

                if ($isDirectory) {
                    $relative = rtrim($relative, '/');
                }

                if ($relative === '') {
                    continue;
                }

                $marker = ($isDirectory ? 'd:' : 'f:') . $relative;
                if (isset($seen[$marker])) {
                    continue;
                }
                $seen[$marker] = true;

                yield new FileMetadata(
                    $relative,
                    $isDirectory ? 0 : $entry['size'],
                    $entry['lastModified'],
                    null,
                    $isDirectory,
                    null,
                );
            }

            foreach ($result['commonPrefixes'] as $commonPrefix) {
                $relative = $this->storagePathFromKey($commonPrefix);
                if ($relative === null) {
                    continue;
                }

                $relative = rtrim($relative, '/');
                if ($relative === '') {
                    continue;
                }

                $marker = 'd:' . $relative;
                if (isset($seen[$marker])) {
                    continue;
                }
                $seen[$marker] = true;

                yield new FileMetadata($relative, 0, 0, null, true, null);
            }

            $token = $result['nextToken'];
            $page++;

            if (!$result['truncated'] || $token === null || $token === '' || $page > 10000) {
                break;
            }
        } while (true);
    }

    public function makeDirectory(string $path): bool
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return true;
        }

        $markerKey = rtrim($this->objectKey($normalized), '/') . '/';
        $response = $this->send(
            'PUT',
            $this->rawPath($markerKey),
            [],
            ['content-type' => 'application/x-directory'],
            '',
        );
        $this->assertSuccessful($response);

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function copy(string $source, string $destination, array $options = []): void
    {
        $sourceNormalized = PathNormalizer::normalizeFile($source);
        $destinationNormalized = PathNormalizer::normalizeFile($destination);
        $sourceKey = $this->objectKey($sourceNormalized);

        $headers = $this->buildObjectHeaders($options);
        $headers['x-amz-copy-source'] = '/' . $this->options->bucket . '/' . PathNormalizer::encodePath($sourceKey);

        $explicit = isset($options['contentType'])
            || isset($options['mimeType'])
            || isset($options['metadata'])
            || isset($options['visibility'])
            || isset($options['acl']);

        if (isset($options['metadataDirective']) && is_string($options['metadataDirective'])) {
            $headers['x-amz-metadata-directive'] = strtoupper($options['metadataDirective']);
        } elseif ($explicit) {
            $headers['x-amz-metadata-directive'] = 'REPLACE';
        }

        $response = $this->send(
            'PUT',
            $this->rawPath($this->objectKey($destinationNormalized)),
            [],
            $headers,
            null,
        );

        if ($response->getStatusCode() === 404) {
            throw new FileNotFoundException('Source file not found: ' . $source);
        }

        $this->assertSuccessful($response);

        $xml = (string) $response->getBody();
        if (trim($xml) !== '') {
            $error = $this->parseErrorXml($xml);
            if ($error['code'] !== null || $error['message'] !== null) {
                $message = 'S3 copy failed';
                if ($error['code'] !== null) {
                    $message .= ' ' . $error['code'];
                }
                if ($error['message'] !== null) {
                    $message .= ': ' . $error['message'];
                }
                throw new S3Exception($message, $response->getStatusCode(), $error['code'], $error['requestId']);
            }
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    public function move(string $source, string $destination, array $options = []): void
    {
        $this->copy($source, $destination, $options);
        $this->delete(PathNormalizer::normalizeFile($source));
    }

    public function path(string $path): string
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return $this->prefix;
        }

        return $this->objectKey($normalized);
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private function objectKey(string $normalizedPath): string
    {
        if ($this->prefix === '' || $normalizedPath === '') {
            return $normalizedPath;
        }

        return $this->prefixWithSlash . $normalizedPath;
    }

    private function rawPath(string $key): string
    {
        if ($this->options->pathStyle) {
            return $key === '' ? $this->bucketBasePath : $this->bucketBasePath . '/' . $key;
        }

        return $this->basePath . '/' . $key;
    }

    private function bucketRawPath(): string
    {
        return $this->rawPath('');
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function send(
        string $method,
        string $rawPath,
        array $query,
        array $headers,
        ?string $body,
        ?string $payloadHash = null,
    ): ResponseInterface {
        $payload = $body ?? '';
        $hash = $payloadHash ?? ($payload === '' ? self::EMPTY_SHA256 : hash('sha256', $payload));
        $signingHeaders = $headers;
        $signingHeaders['host'] = $this->hostHeader;
        $signingHeaders['x-amz-content-sha256'] = $hash;

        $signedHeaders = $this->signer->signRequest(
            $method,
            $rawPath,
            $query,
            $signingHeaders,
            $hash,
            $this->now(),
        );

        $canonicalQuery = SigV4Signer::canonicalQuery($query);
        $url = $this->scheme . '://' . $this->hostHeader . SigV4Signer::canonicalUri($rawPath);
        if ($canonicalQuery !== '') {
            $url .= '?' . $canonicalQuery;
        }

        $request = new Request($method, $url, $signedHeaders, $body ?? '');

        try {
            return $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new S3Exception('S3 request failed: ' . $exception->getMessage(), 0, null, null, $exception);
        }
    }

    private function headObject(string $path): ResponseInterface
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $response = $this->send('HEAD', $this->rawPath($this->objectKey($normalized)), [], [], null);
        if ($response->getStatusCode() === 404) {
            throw new FileNotFoundException('File not found: ' . $path);
        }
        $this->assertSuccessful($response);

        return $response;
    }

    private function assertSuccessful(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return;
        }

        $this->throwS3Error($response);
    }

    private function throwS3Error(ResponseInterface $response, ?string $body = null): never
    {
        $status = $response->getStatusCode();
        $xml = $body ?? (string) $response->getBody();
        $error = $this->parseErrorXml($xml);
        $message = 'S3 request failed with status ' . $status;

        if ($error['code'] !== null || $error['message'] !== null) {
            $message = 'S3 error';
            if ($error['code'] !== null) {
                $message .= ' ' . $error['code'];
            }
            if ($error['message'] !== null) {
                $message .= ': ' . $error['message'];
            }
        }

        throw new S3Exception($message, $status, $error['code'], $error['requestId']);
    }

    /**
     * @return array{code: ?string, message: ?string, requestId: ?string}
     */
    private function parseErrorXml(string $xml): array
    {
        if (trim($xml) === '') {
            return ['code' => null, 'message' => null, 'requestId' => null];
        }

        $simple = self::simpleXmlBody($xml);
        if ($simple !== null) {
            $fast = $this->parseErrorXmlFast($simple);
            if ($fast !== null) {
                return $fast;
            }
        }

        try {
            $document = $this->parseXml($xml);
        } catch (S3Exception) {
            return ['code' => null, 'message' => null, 'requestId' => null];
        }

        $root = $document->documentElement;
        if ($root === null) {
            return ['code' => null, 'message' => null, 'requestId' => null];
        }

        $errorElement = $root;
        if ($root->localName !== 'Error') {
            $errors = self::childElements($root, 'Error');
            if ($errors === []) {
                return ['code' => null, 'message' => null, 'requestId' => null];
            }
            $errorElement = $errors[0];
        }

        return [
            'code' => self::childText($errorElement, 'Code'),
            'message' => self::childText($errorElement, 'Message'),
            'requestId' => self::childText($errorElement, 'RequestId') ?? self::childText($root, 'RequestId'),
        ];
    }

    private function parseXml(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (!$loaded) {
            throw new S3Exception('Unable to parse S3 XML response');
        }

        return $document;
    }

    /**
     * @return list<DOMElement>
     */
    private static function childElements(DOMElement $parent, string $name): array
    {
        $result = [];

        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $name) {
                $result[] = $node;
            }
        }

        return $result;
    }

    private static function childText(DOMElement $parent, string $name): ?string
    {
        $children = self::childElements($parent, $name);
        if ($children === []) {
            return null;
        }

        return trim($children[0]->textContent);
    }

    /**
     * @return array{
     *     entries: list<array{key: string, size: int, lastModified: int}>,
     *     commonPrefixes: list<string>,
     *     nextToken: ?string,
     *     truncated: bool
     * }
     */
    private function fetchListPage(string $prefix, ?string $delimiter, ?string $continuationToken): array
    {
        $query = ['list-type' => '2'];
        if ($prefix !== '') {
            $query['prefix'] = $prefix;
        }
        if ($delimiter !== null) {
            $query['delimiter'] = $delimiter;
        }
        if ($continuationToken !== null && $continuationToken !== '') {
            $query['continuation-token'] = $continuationToken;
        }

        $response = $this->send('GET', $this->bucketRawPath(), $query, [], null);
        $this->assertSuccessful($response);
        $body = (string) $response->getBody();
        $simple = self::simpleXmlBody($body);
        if ($simple !== null) {
            $fast = $this->parseListXmlFast($simple);
            if ($fast !== null) {
                return $fast;
            }
        }

        $document = $this->parseXml($body);
        $root = $document->documentElement;
        if ($root === null) {
            throw new S3Exception('Empty S3 list response');
        }

        $entries = [];
        foreach (self::childElements($root, 'Contents') as $content) {
            $key = self::childText($content, 'Key');
            if ($key === null || $key === '') {
                continue;
            }

            $sizeText = self::childText($content, 'Size');
            $modifiedText = self::childText($content, 'LastModified');
            $modified = $modifiedText === null ? false : strtotime($modifiedText);

            $entries[] = [
                'key' => $key,
                'size' => max(0, (int) ($sizeText ?? '0')),
                'lastModified' => $modified === false ? 0 : $modified,
            ];
        }

        $commonPrefixes = [];
        foreach (self::childElements($root, 'CommonPrefixes') as $commonPrefix) {
            $prefixText = self::childText($commonPrefix, 'Prefix');
            if ($prefixText !== null && $prefixText !== '') {
                $commonPrefixes[] = $prefixText;
            }
        }

        $nextToken = self::childText($root, 'NextContinuationToken');
        $truncatedText = self::childText($root, 'IsTruncated');

        return [
            'entries' => $entries,
            'commonPrefixes' => $commonPrefixes,
            'nextToken' => $nextToken === '' ? null : $nextToken,
            'truncated' => $truncatedText !== null && strtolower($truncatedText) === 'true',
        ];
    }

    private static function simpleXmlBody(string $xml): ?string
    {
        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        $xml = ltrim($xml, " \t\r\n");
        if (str_starts_with($xml, '<?xml')) {
            $end = strpos($xml, '?>');
            if ($end === false) {
                return null;
            }
            $xml = ltrim(substr($xml, $end + 2), " \t\r\n");
        }

        if ($xml === '' || str_contains($xml, '<!') || str_contains($xml, '<?')) {
            return null;
        }

        return $xml;
    }

    /**
     * @return array{
     *     entries: list<array{key: string, size: int, lastModified: int}>,
     *     commonPrefixes: list<string>,
     *     nextToken: ?string,
     *     truncated: bool
     * }|null
     */
    private function parseListXmlFast(string $body): ?array
    {
        $prefix = '(?:[A-Za-z_][A-Za-z0-9_.-]*:)?';
        if (preg_match('~\A<' . $prefix . 'ListBucketResult\b[^>]*/>\s*\z~s', $body) === 1) {
            return [
                'entries' => [],
                'commonPrefixes' => [],
                'nextToken' => null,
                'truncated' => false,
            ];
        }

        if (preg_match('~\A<' . $prefix . 'ListBucketResult\b[^>]*>(.*)</' . $prefix . 'ListBucketResult>\s*\z~s', $body, $rootMatch) !== 1) {
            return null;
        }
        $rootXml = $rootMatch[1];

        $entries = [];
        if (preg_match_all('~<' . $prefix . 'Contents\b[^>]*>(.*?)</' . $prefix . 'Contents>~s', $rootXml, $contentMatches) > 0) {
            foreach ($contentMatches[1] as $contentXml) {
                $key = self::fastTagText($contentXml, 'Key');
                if ($key === false) {
                    return null;
                }
                if ($key === null || $key === '') {
                    continue;
                }

                $sizeText = self::fastTagText($contentXml, 'Size');
                if ($sizeText === false) {
                    return null;
                }
                $modifiedText = self::fastTagText($contentXml, 'LastModified');
                if ($modifiedText === false) {
                    return null;
                }
                $modified = $modifiedText === null ? false : strtotime($modifiedText);

                $entries[] = [
                    'key' => $key,
                    'size' => max(0, (int) ($sizeText ?? '0')),
                    'lastModified' => $modified === false ? 0 : $modified,
                ];
            }
        }

        $commonPrefixes = [];
        if (preg_match_all('~<' . $prefix . 'CommonPrefixes\b[^>]*>(.*?)</' . $prefix . 'CommonPrefixes>~s', $rootXml, $commonPrefixMatches) > 0) {
            foreach ($commonPrefixMatches[1] as $commonPrefixXml) {
                $prefixText = self::fastTagText($commonPrefixXml, 'Prefix');
                if ($prefixText === false) {
                    return null;
                }
                if ($prefixText !== null && $prefixText !== '') {
                    $commonPrefixes[] = $prefixText;
                }
            }
        }

        $nextToken = self::fastTagText($rootXml, 'NextContinuationToken');
        $truncatedText = self::fastTagText($rootXml, 'IsTruncated');
        if ($nextToken === false || $truncatedText === false) {
            return null;
        }

        return [
            'entries' => $entries,
            'commonPrefixes' => $commonPrefixes,
            'nextToken' => $nextToken === '' ? null : $nextToken,
            'truncated' => $truncatedText !== null && strtolower($truncatedText) === 'true',
        ];
    }

    /**
     * @return array{code: ?string, message: ?string, requestId: ?string}|null
     */
    private function parseErrorXmlFast(string $body): ?array
    {
        $prefix = '(?:[A-Za-z_][A-Za-z0-9_.-]*:)?';
        if (preg_match('~\A<' . $prefix . 'Error\b[^>]*>(.*)</' . $prefix . 'Error>\s*\z~s', $body, $rootMatch) === 1) {
            $errorXml = $rootMatch[1];
            $rootXml = $errorXml;
        } elseif (preg_match('~\A<' . $prefix . 'DeleteResult\b[^>]*>(.*)</' . $prefix . 'DeleteResult>\s*\z~s', $body, $rootMatch) === 1) {
            $rootXml = $rootMatch[1];
            $errorXml = self::extractElementRaw($rootXml, 'Error');
            if ($errorXml === null) {
                return ['code' => null, 'message' => null, 'requestId' => null];
            }
            if ($errorXml === false) {
                return null;
            }
        } else {
            return null;
        }

        $code = self::fastTagText($errorXml, 'Code');
        $message = self::fastTagText($errorXml, 'Message');
        $requestId = self::fastTagText($errorXml, 'RequestId');
        if ($code === false || $message === false || $requestId === false) {
            return null;
        }
        if ($requestId === null) {
            $requestId = self::fastTagText($rootXml, 'RequestId');
            if ($requestId === false) {
                return null;
            }
        }

        return ['code' => $code, 'message' => $message, 'requestId' => $requestId];
    }

    private static function fastTagText(string $xml, string $tag): string|false|null
    {
        $raw = self::extractElementRaw($xml, $tag);
        if ($raw === false || $raw === null) {
            return $raw;
        }
        if (str_contains($raw, '<')) {
            return false;
        }

        return trim(html_entity_decode($raw, ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }

    private static function extractElementRaw(string $xml, string $tag): string|false|null
    {
        $quoted = preg_quote($tag, '~');
        $prefix = '(?:[A-Za-z_][A-Za-z0-9_.-]*:)?';
        $pattern = '~<' . $prefix . $quoted . '\b([^>]*?)(/)?>~s';
        if (preg_match($pattern, $xml, $open, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $attributes = $open[1][0] ?? '';
        if (str_contains($attributes, '"') || str_contains($attributes, "'") || str_contains($attributes, '<')) {
            return false;
        }
        if (($open[2][0] ?? '') === '/') {
            return '';
        }

        $start = $open[0][1] + strlen($open[0][0]);
        $closing = '~</' . $prefix . $quoted . '\s*>~';
        if (preg_match($closing, $xml, $close, PREG_OFFSET_CAPTURE, $start) !== 1) {
            return false;
        }

        return substr($xml, $start, $close[0][1] - $start);
    }

    /**
     * @return list<string>
     */
    private function listObjectKeys(string $keyPrefix): array
    {
        $keys = [];
        $token = null;
        $page = 0;

        do {
            $result = $this->fetchListPage($keyPrefix, null, $token);
            foreach ($result['entries'] as $entry) {
                $keys[] = $entry['key'];
            }

            $token = $result['nextToken'];
            $page++;
            if (!$result['truncated'] || $token === null || $token === '' || $page > 10000) {
                break;
            }
        } while (true);

        return $keys;
    }

    private function storagePathFromKey(string $key): ?string
    {
        if ($this->prefixWithSlash !== '') {
            if (!str_starts_with($key, $this->prefixWithSlash)) {
                return null;
            }
            $key = substr($key, strlen($this->prefixWithSlash));
        }

        if ($key === '') {
            return '';
        }

        try {
            return PathNormalizer::normalize($key);
        } catch (InvalidPathException) {
            return null;
        }
    }

    /**
     * @param list<string> $keys
     */
    private function deleteObjects(array $keys): void
    {
        foreach (array_chunk($keys, 1000) as $chunk) {
            $body = '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Delete xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Quiet>true</Quiet>';

            foreach ($chunk as $key) {
                $body .= '<Object><Key>' . htmlspecialchars($key, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</Key></Object>';
            }

            $body .= '</Delete>';

            $response = $this->send(
                'POST',
                $this->bucketRawPath(),
                ['delete' => ''],
                [
                    'content-type' => 'application/xml',
                    'content-md5' => base64_encode(md5($body, true)),
                ],
                $body,
            );
            $this->assertSuccessful($response);

            $xml = (string) $response->getBody();
            $error = $this->parseErrorXml($xml);
            if ($error['code'] !== null || $error['message'] !== null) {
                $message = 'S3 delete failed';
                if ($error['code'] !== null) {
                    $message .= ' ' . $error['code'];
                }
                if ($error['message'] !== null) {
                    $message .= ': ' . $error['message'];
                }
                throw new S3Exception($message, $response->getStatusCode(), $error['code'], $error['requestId']);
            }
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    private function buildObjectHeaders(array $options): array
    {
        $headers = [];

        $contentType = null;
        if (isset($options['contentType']) && is_string($options['contentType'])) {
            $contentType = $options['contentType'];
        } elseif (isset($options['mimeType']) && is_string($options['mimeType'])) {
            $contentType = $options['mimeType'];
        }

        if ($contentType !== null && $contentType !== '') {
            $headers['content-type'] = $contentType;
        }

        $acl = $this->resolveAcl($options);
        if ($acl !== null) {
            $headers['x-amz-acl'] = $acl;
        }

        if (isset($options['metadata'])) {
            if (!is_array($options['metadata'])) {
                throw new InvalidConfigurationException('Metadata option must be an array');
            }

            foreach ($options['metadata'] as $name => $value) {
                if (!is_string($name) || preg_match('/^[A-Za-z0-9_.-]+$/', $name) !== 1) {
                    throw new InvalidConfigurationException('Invalid S3 metadata key');
                }
                if (!is_scalar($value)) {
                    throw new InvalidConfigurationException('S3 metadata values must be scalar');
                }
                $headers['x-amz-meta-' . strtolower($name)] = (string) $value;
            }
        }

        return $headers;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveAcl(array $options): ?string
    {
        if (isset($options['acl'])) {
            if (!is_string($options['acl']) || $options['acl'] === '') {
                throw new InvalidConfigurationException('ACL option must be a non-empty string');
            }

            return $options['acl'];
        }

        if (isset($options['visibility'])) {
            $visibility = $options['visibility'];
            if ($visibility instanceof Visibility) {
                return $visibility === Visibility::Public ? 'public-read' : 'private';
            }
            if (is_string($visibility)) {
                if ($visibility === Visibility::Public->value) {
                    return 'public-read';
                }
                if ($visibility === Visibility::Private->value) {
                    return 'private';
                }
            }
            throw new InvalidConfigurationException('Invalid visibility option');
        }

        return $this->options->defaultAcl !== '' ? $this->options->defaultAcl : null;
    }
}
