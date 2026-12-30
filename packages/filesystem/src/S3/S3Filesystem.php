<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3;

use DateTimeInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Filesystem\Exception\FileNotFoundException;
use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Exception\InvalidPathException;
use Renesans\Filesystem\Exception\S3Exception;
use Renesans\Filesystem\Exception\UnableToReadFileException;
use Renesans\Filesystem\Exception\UnableToWriteFileException;
use Renesans\Filesystem\ExclusiveFilesystemInterface;
use Renesans\Filesystem\FileMetadata;
use Renesans\Filesystem\FilesystemInterface;
use Renesans\Filesystem\Internal\Expiration;
use Renesans\Filesystem\PathNormalizer;
use Renesans\Filesystem\S3\Internal\S3BatchDeleter;
use Renesans\Filesystem\S3\Internal\S3ErrorMapper;
use Renesans\Filesystem\S3\Internal\S3ObjectHeaders;
use Renesans\Filesystem\S3\Internal\S3ObjectLister;
use Renesans\Filesystem\S3\Internal\S3PathResolver;
use Renesans\Filesystem\S3\Internal\S3RequestSender;
use Renesans\Filesystem\S3\Internal\S3XmlParser;
use Renesans\Http\Message\Stream;

final class S3Filesystem implements FilesystemInterface, ExclusiveFilesystemInterface
{
    private const MAX_PRESIGN_TTL = 604800;

    private readonly S3PathResolver $paths;

    private readonly S3RequestSender $sender;

    private readonly S3ErrorMapper $errors;

    private readonly S3ObjectLister $lister;

    private readonly S3ObjectHeaders $objectHeaders;

    private readonly S3BatchDeleter $batchDeleter;

    /**
     * @param (callable(): int)|null $clock
     */
    public function __construct(
        private readonly S3Options $options,
        private readonly ClientInterface $client,
        ?callable $clock = null,
    ) {
        $this->paths = new S3PathResolver($options);
        $signer = new SigV4Signer(
            $options->accessKey,
            $options->secretKey,
            $options->region,
            $options->sessionToken,
        );
        $this->sender = new S3RequestSender($client, $signer, $this->paths, $clock);
        $xml = new S3XmlParser();
        $this->errors = new S3ErrorMapper($xml);
        $this->lister = new S3ObjectLister($this->sender, $this->paths, $this->errors, $xml);
        $this->objectHeaders = new S3ObjectHeaders($options);
        $this->batchDeleter = new S3BatchDeleter($this->sender, $this->paths, $this->errors);
    }

    public function read(string $path): StreamInterface
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $response = $this->send('GET', $normalized, [], [], null);
        if ($response->getStatusCode() === 404) {
            throw new FileNotFoundException('File not found: ' . $path);
        }
        $this->errors->assertSuccessful($response);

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
        $this->putInternal($path, $contents, $options, false);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function writeStreamExclusive(string $path, StreamInterface $stream, array $options = []): bool
    {
        return $this->putInternal($path, $stream, $options, true);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function putInternal(string $path, string|StreamInterface $contents, array $options, bool $exclusive): bool
    {
        $normalized = PathNormalizer::normalizeFile($path);

        if ($contents instanceof StreamInterface) {
            if (!$contents->isReadable()) {
                throw new UnableToWriteFileException('Stream is not readable');
            }
            if ($contents->isSeekable()) {
                $contents->rewind();
            }
            $body = $contents;
        } else {
            $body = $contents;
        }

        $headers = $this->objectHeaders->build($options);

        if ($exclusive) {
            $headers['if-none-match'] = '*';
        }

        $response = $this->send('PUT', $normalized, [], $headers, $body);
        $status = $response->getStatusCode();

        if ($exclusive && ($status === 412 || $status === 409)) {
            return false;
        }

        $this->errors->assertSuccessful($response);

        return true;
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

        $handle = self::quietMixed(fn (): mixed => fopen($sourcePath, 'rb'));

        if ($handle === false) {
            throw new UnableToReadFileException('Unable to read source file: ' . $sourcePath);
        }

        try {
            $stream = new Stream($handle);
            $this->put($path, $stream, $options);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    public function exists(string $path): bool
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $response = $this->send('HEAD', $normalized, [], [], null);
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return true;
        }

        if ($status === 404) {
            return false;
        }

        $this->errors->throwS3Error($response);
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
            $response = $this->send('DELETE', $normalized, [], [], null);
            $status = $response->getStatusCode();

            if ($status === 404) {
                $result = false;
                continue;
            }

            if ($status >= 200 && $status < 300) {
                continue;
            }

            $this->errors->throwS3Error($response);
        }

        return $result;
    }

    public function deleteDirectory(string $directory): bool
    {
        $normalized = PathNormalizer::normalize($directory);
        if ($normalized === '') {
            throw new InvalidPathException('Directory must not be empty');
        }

        $keys = $this->lister->listObjectKeys($this->paths->objectKey($normalized) . '/');
        if ($keys === []) {
            return true;
        }

        $this->batchDeleter->deleteObjects($keys);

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
        $key = $this->paths->objectKey($normalized);

        if ($this->paths->publicBaseUrl() !== null) {
            return $this->paths->publicUrlForKey($key);
        }

        if ($ttl !== null) {
            return $this->temporaryUrl($normalized, $ttl);
        }

        return $this->paths->absoluteUrl($this->paths->rawPath($key));
    }

    public function temporaryUrl(string $path, DateTimeInterface|int $expires): string
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $now = $this->sender->now();
        $expiresAt = Expiration::toTimestamp($expires, $now);
        $ttl = $expiresAt - $now;

        if ($ttl < 1 || $ttl > self::MAX_PRESIGN_TTL) {
            throw new InvalidConfigurationException('Presigned URL expiry must be between 1 second and 7 days');
        }

        $rawPath = $this->paths->rawPath($this->paths->objectKey($normalized));
        $query = $this->sender->presignGet($rawPath, $now, $ttl);

        return $this->paths->absoluteUrl($rawPath) . '?' . $query;
    }

    public function listContents(string $directory = '', bool $recursive = false): iterable
    {
        yield from $this->lister->listContents($directory, $recursive);
    }

    public function makeDirectory(string $path): bool
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return true;
        }

        $markerKey = rtrim($this->paths->objectKey($normalized), '/') . '/';
        $response = $this->sender->send(
            'PUT',
            $this->paths->rawPath($markerKey),
            [],
            ['content-type' => 'application/x-directory'],
            '',
        );
        $this->errors->assertSuccessful($response);

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function copy(string $source, string $destination, array $options = []): void
    {
        $sourceNormalized = PathNormalizer::normalizeFile($source);
        $destinationNormalized = PathNormalizer::normalizeFile($destination);
        $sourceKey = $this->paths->objectKey($sourceNormalized);

        $headers = $this->objectHeaders->build($options);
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

        $response = $this->send('PUT', $destinationNormalized, [], $headers, null);

        if ($response->getStatusCode() === 404) {
            throw new FileNotFoundException('Source file not found: ' . $source);
        }

        $this->errors->assertSuccessful($response);
        $this->errors->assertBodyHasNoErrors($response, 'S3 copy failed');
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
            return $this->paths->prefix();
        }

        return $this->paths->objectKey($normalized);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function send(
        string $method,
        string $normalizedPath,
        array $query,
        array $headers,
        string|StreamInterface|null $body,
    ): ResponseInterface {
        $rawPath = $this->paths->rawPath($this->paths->objectKey($normalizedPath));

        return $this->sender->send($method, $rawPath, $query, $headers, $body);
    }

    private function headObject(string $path): ResponseInterface
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $response = $this->send('HEAD', $normalized, [], [], null);
        if ($response->getStatusCode() === 404) {
            throw new FileNotFoundException('File not found: ' . $path);
        }
        $this->errors->assertSuccessful($response);

        return $response;
    }

    private static function quietMixed(callable $operation): mixed
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
