<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Upload;

use finfo;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Renesans\Filesystem\Exception\FilesystemException;
use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Exception\InvalidUploadException;
use Renesans\Filesystem\Exception\UploadException;
use Renesans\Filesystem\Exception\UploadTooLargeException;
use Renesans\Filesystem\ExclusiveFilesystemInterface;
use Renesans\Filesystem\FilesystemInterface;
use Renesans\Filesystem\PathNormalizer;
use Renesans\Http\Message\StreamFactory;
use Throwable;

final class UploadManager
{
    private const MIME_CACHE_LIMIT = 128;

    private readonly StreamFactory $streams;

    private ?finfo $finfo = null;

    /** @var array<string, string> */
    private array $mimeCache = [];

    public function __construct(
        private readonly FilesystemInterface $filesystem,
    ) {
        $this->streams = new StreamFactory();
    }

    /**
     * @param UploadOptions|array<string, mixed> $options
     */
    public function store(
        UploadedFileInterface $file,
        string $directory,
        ?string $name = null,
        UploadOptions|array $options = [],
    ): StoredFile {
        $settings = $options instanceof UploadOptions ? $options : UploadOptions::fromArray($options);
        $this->assertUploadStatus($file->getError());

        $declaredSize = $file->getSize();
        if ($declaredSize !== null && $settings->maxSize > 0 && $declaredSize > $settings->maxSize) {
            throw new UploadTooLargeException('Uploaded file exceeds maximum allowed size of ' . $settings->maxSize . ' bytes');
        }

        try {
            $sourceStream = $file->getStream();
        } catch (Throwable $exception) {
            throw new InvalidUploadException('Unable to access uploaded file stream', 0, $exception);
        }

        try {
            $prepared = $this->prepareStream($sourceStream, $settings->maxSize);
        } catch (FilesystemException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new InvalidUploadException('Unable to read uploaded file', 0, $exception);
        }

        try {
            $clientFilename = $file->getClientFilename();
            $sanitizedOriginal = $clientFilename !== null ? $this->sanitizeName($clientFilename, 'upload') : '';
            $mimeType = $this->detectMimeType($prepared['prefix'], $file->getClientMediaType());
            $this->assertMimeTypeAllowed($mimeType, $settings);

            $finalName = $this->resolveFinalName($name, $sanitizedOriginal, $settings);
            $this->assertExtensionAllowed($finalName, $settings);

            $normalizedDirectory = PathNormalizer::normalize($directory);
            $putOptions = $settings->putOptions;
            if ($settings->visibility !== null) {
                $putOptions['visibility'] = $settings->visibility;
            }
            $putOptions['contentType'] = $mimeType;

            if ($this->filesystem instanceof ExclusiveFilesystemInterface) {
                $path = $this->writeExclusive(
                    $this->filesystem,
                    $normalizedDirectory,
                    $finalName,
                    $prepared['stream'],
                    $putOptions,
                );
            } else {
                $path = $this->uniquePath($normalizedDirectory, $finalName);
                $this->filesystem->writeStream($path, $prepared['stream'], $putOptions);
            }

            $url = null;
            try {
                $url = $this->filesystem->url($path);
            } catch (Throwable) {
                $url = null;
            }

            return new StoredFile(
                $path,
                $sanitizedOriginal,
                $prepared['size'] ?? $declaredSize ?? 0,
                $mimeType,
                $url,
                $settings->visibility,
            );
        } finally {
            if ($prepared['owned']) {
                try {
                    $prepared['stream']->close();
                } catch (Throwable) {
                    \error_clear_last();
                }
            }
        }
    }

    private function assertUploadStatus(int $error): void
    {
        if ($error === UPLOAD_ERR_OK) {
            return;
        }

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new UploadTooLargeException('Uploaded file exceeds maximum allowed size');
        }

        $messages = [
            UPLOAD_ERR_PARTIAL => 'Uploaded file was only partially uploaded',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary upload directory',
            UPLOAD_ERR_CANT_WRITE => 'Unable to write uploaded file to disk',
            UPLOAD_ERR_EXTENSION => 'Upload was stopped by a PHP extension',
        ];

        throw new InvalidUploadException($messages[$error] ?? 'Unknown upload error: ' . $error);
    }

    /**
     * @return array{stream: StreamInterface, prefix: string, size: ?int, owned: bool}
     */
    private function prepareStream(StreamInterface $stream, int $maxSize): array
    {
        if (!$stream->isReadable()) {
            throw new InvalidUploadException('Uploaded file stream is not readable');
        }

        if ($stream->isSeekable()) {
            $stream->rewind();
            $actualSize = $stream->getSize();
            if ($actualSize !== null && $maxSize > 0 && $actualSize > $maxSize) {
                throw new UploadTooLargeException('Uploaded file exceeds maximum allowed size of ' . $maxSize . ' bytes');
            }

            if ($actualSize === null && $maxSize > 0) {
                $prefix = '';
                $prefixLength = 0;
                $total = 0;

                while (!$stream->eof()) {
                    $readLength = 65536;
                    $remaining = $maxSize - $total;

                    if ($remaining < 65535) {
                        $readLength = max(1, $remaining + 1);
                    }

                    $chunk = $stream->read($readLength);
                    if ($chunk === '') {
                        break;
                    }

                    $chunkLength = strlen($chunk);
                    $total += $chunkLength;

                    if ($total > $maxSize) {
                        throw new UploadTooLargeException(
                            'Uploaded file exceeds maximum allowed size of ' . $maxSize . ' bytes',
                        );
                    }

                    if ($prefixLength < 8192) {
                        $take = min($chunkLength, 8192 - $prefixLength);
                        $prefix .= $take === $chunkLength ? $chunk : substr($chunk, 0, $take);
                        $prefixLength += $take;
                    }
                }

                $stream->rewind();

                return ['stream' => $stream, 'prefix' => $prefix, 'size' => $total, 'owned' => false];
            }

            $prefix = '';
            $prefixLength = 0;
            while ($prefixLength < 8192 && !$stream->eof()) {
                $chunk = $stream->read(8192 - $prefixLength);
                if ($chunk === '') {
                    break;
                }
                $prefix .= $chunk;
                $prefixLength += strlen($chunk);
            }
            $stream->rewind();

            return ['stream' => $stream, 'prefix' => $prefix, 'size' => $actualSize, 'owned' => false];
        }

        $memoryLimit = 2097152;
        $resource = null;
        $buffer = '';
        $prefix = '';
        $prefixLength = 0;
        $total = 0;

        try {
            while (!$stream->eof()) {
                $readLength = 65536;

                if ($maxSize > 0) {
                    $remaining = $maxSize - $total;
                    if ($remaining < 65535) {
                        $readLength = max(1, $remaining + 1);
                    }
                }

                $chunk = $stream->read($readLength);
                if ($chunk === '') {
                    break;
                }

                $chunkLength = strlen($chunk);
                $total += $chunkLength;
                if ($maxSize > 0 && $total > $maxSize) {
                    throw new UploadTooLargeException('Uploaded file exceeds maximum allowed size of ' . $maxSize . ' bytes');
                }

                if ($prefixLength < 8192) {
                    $take = min($chunkLength, 8192 - $prefixLength);
                    $prefix .= $take === $chunkLength ? $chunk : substr($chunk, 0, $take);
                    $prefixLength += $take;
                }

                if ($resource === null) {
                    if (strlen($buffer) + $chunkLength <= $memoryLimit) {
                        $buffer .= $chunk;

                        continue;
                    }

                    // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                    $resource = @fopen('php://temp/maxmemory:2097152', 'w+b');
                    if ($resource === false) {
                        throw new InvalidUploadException('Unable to allocate temporary upload stream');
                    }

                    if ($buffer !== '') {
                        $this->writeBufferedChunk($resource, $buffer);
                        $buffer = '';
                    }
                }

                $this->writeBufferedChunk($resource, $chunk);
            }

            if ($resource === null) {
                $buffered = $this->streams->createStream($buffer);
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            } else {
                @rewind($resource);
                $buffered = $this->streams->createStreamFromResource($resource);
            }

            return ['stream' => $buffered, 'prefix' => $prefix, 'size' => $total, 'owned' => true];
        } catch (Throwable $exception) {
            if (is_resource($resource)) {
                fclose($resource);
            }
            throw $exception;
        }
    }

    /**
     * @param resource $resource
     */
    private function writeBufferedChunk(mixed $resource, string $chunk): void
    {
        $offset = 0;
        $length = strlen($chunk);

        while ($offset < $length) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @fwrite($resource, $offset === 0 ? $chunk : substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new InvalidUploadException('Unable to buffer uploaded file stream');
            }
            $offset += $written;
        }
    }

    private function detectMimeType(string $prefix, ?string $clientMediaType): string
    {
        $cacheKey = hash('sha256', $prefix, true);
        $cached = $this->mimeCache[$cacheKey] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $detected = $this->finfo()->buffer($prefix);
        if (is_string($detected) && $detected !== '') {
            $normalized = $this->normalizeMimeType($detected);
            if (count($this->mimeCache) >= self::MIME_CACHE_LIMIT) {
                $this->mimeCache = [];
            }
            $this->mimeCache[$cacheKey] = $normalized;

            return $normalized;
        }

        if ($clientMediaType !== null && trim($clientMediaType) !== '') {
            return $this->normalizeMimeType($clientMediaType);
        }

        return 'application/octet-stream';
    }

    private function finfo(): finfo
    {
        return $this->finfo ??= new finfo(FILEINFO_MIME_TYPE);
    }

    private function normalizeMimeType(string $mime): string
    {
        $semicolon = strpos($mime, ';');
        if ($semicolon !== false) {
            $mime = substr($mime, 0, $semicolon);
        }
        $normalized = strtolower(trim($mime));

        return $normalized === '' ? 'application/octet-stream' : $normalized;
    }

    private function resolveFinalName(?string $name, string $sanitizedOriginal, UploadOptions $settings): string
    {
        if ($name !== null) {
            return $this->sanitizeName($name, 'upload');
        }

        if ($settings->preserveOriginalName && $sanitizedOriginal !== '') {
            return $sanitizedOriginal;
        }

        if ($settings->randomName) {
            $extension = pathinfo($sanitizedOriginal, PATHINFO_EXTENSION);
            $random = bin2hex(random_bytes(16));

            return $extension !== '' ? $random . '.' . strtolower($extension) : $random;
        }

        return $sanitizedOriginal !== '' ? $sanitizedOriginal : 'upload';
    }

    private function sanitizeName(string $name, string $fallback): string
    {
        $normalized = str_replace('\\', '/', $name);
        $base = basename($normalized);
        $base = preg_replace('/[\x00-\x1F\x7F]/u', '', $base) ?? '';
        $base = trim($base, " .\t");
        if ($base === '' || $base === '.' || $base === '..') {
            return $fallback;
        }

        $parts = explode('.', $base);
        $extension = '';
        if (count($parts) > 1) {
            $candidateExtension = strtolower((string) array_pop($parts));
            $candidateExtension = preg_replace('/[^a-z0-9]/', '', $candidateExtension) ?? '';
            if (strlen($candidateExtension) > 16) {
                $candidateExtension = substr($candidateExtension, 0, 16);
            }
            $extension = $candidateExtension;
        }

        $cleanParts = [];
        foreach ($parts as $part) {
            $clean = preg_replace('/[^\p{L}\p{N}_-]+/u', '_', $part) ?? '';
            $clean = trim($clean, '_-');
            if ($clean !== '') {
                $cleanParts[] = $clean;
            }
        }

        $cleanBase = $cleanParts === [] ? $fallback : implode('_', $cleanParts);

        return $extension !== '' ? $cleanBase . '.' . $extension : $cleanBase;
    }

    private function assertExtensionAllowed(string $filename, UploadOptions $options): void
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $allowed = $this->normalizeExtensionList($options->allowedExtensions);
        $denied = $this->normalizeExtensionList($options->deniedExtensions);

        if (in_array($extension, $denied, true)) {
            throw new InvalidUploadException('File extension is not allowed: ' . ($extension === '' ? '(none)' : $extension));
        }

        if ($allowed !== [] && !in_array($extension, $allowed, true)) {
            throw new InvalidUploadException('File extension is not allowed: ' . ($extension === '' ? '(none)' : $extension));
        }
    }

    /**
     * @param list<string> $extensions
     * @return list<string>
     */
    private function normalizeExtensionList(array $extensions): array
    {
        $result = [];
        foreach ($extensions as $extension) {
            $normalized = strtolower(ltrim(trim($extension), '.'));
            if ($normalized !== '') {
                $result[] = $normalized;
            }
        }

        return $result;
    }

    private function assertMimeTypeAllowed(string $mimeType, UploadOptions $options): void
    {
        foreach ($options->deniedMimeTypes as $rule) {
            if ($this->matchesMimeType($mimeType, $this->normalizeMimeRule($rule))) {
                throw new InvalidUploadException('File MIME type is not allowed: ' . $mimeType);
            }
        }

        if ($options->allowedMimeTypes === []) {
            return;
        }

        foreach ($options->allowedMimeTypes as $rule) {
            if ($this->matchesMimeType($mimeType, $this->normalizeMimeRule($rule))) {
                return;
            }
        }

        throw new InvalidUploadException('File MIME type is not allowed: ' . $mimeType);
    }

    private function normalizeMimeRule(mixed $rule): string
    {
        if (!is_string($rule)) {
            throw new InvalidConfigurationException('MIME type lists must contain strings');
        }

        $semicolon = strpos($rule, ';');
        if ($semicolon !== false) {
            $rule = substr($rule, 0, $semicolon);
        }

        return strtolower(trim($rule));
    }

    private function matchesMimeType(string $mimeType, string $rule): bool
    {
        if ($rule === '*' || $rule === '*/*') {
            return true;
        }

        if (str_ends_with($rule, '/*')) {
            return str_starts_with($mimeType, substr($rule, 0, -1));
        }

        return $mimeType === $rule;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function writeExclusive(
        ExclusiveFilesystemInterface $filesystem,
        string $directory,
        string $filename,
        StreamInterface $stream,
        array $options,
    ): string {
        for ($counter = 0; $counter <= 1000; $counter++) {
            if ($counter > 0) {
                $dot = strrpos($filename, '.');
                $candidate = $dot !== false && $dot > 0
                    ? substr($filename, 0, $dot) . '-' . $counter . substr($filename, $dot)
                    : $filename . '-' . $counter;
            } else {
                $candidate = $filename;
            }

            $path = $directory === '' ? $candidate : $directory . '/' . $candidate;

            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            if ($filesystem->writeStreamExclusive($path, $stream, $options)) {
                return $path;
            }
        }

        throw new UploadException('Unable to generate unique filename for: ' . $filename);
    }

    private function uniquePath(string $directory, string $filename): string
    {
        $candidate = $filename;
        $path = $directory === '' ? $candidate : $directory . '/' . $candidate;
        $counter = 0;

        while ($this->filesystem->exists($path)) {
            $counter++;
            if ($counter > 1000) {
                throw new UploadException('Unable to generate unique filename for: ' . $filename);
            }

            $dot = strrpos($filename, '.');
            if ($dot !== false && $dot > 0) {
                $candidate = substr($filename, 0, $dot) . '-' . $counter . substr($filename, $dot);
            } else {
                $candidate = $filename . '-' . $counter;
            }
            $path = $directory === '' ? $candidate : $directory . '/' . $candidate;
        }

        return $path;
    }
}
