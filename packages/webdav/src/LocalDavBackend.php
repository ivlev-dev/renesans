<?php

declare(strict_types=1);

namespace Renesans\WebDav;

use DateTimeImmutable;
use FilesystemIterator;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Renesans\Http\Message\StreamFactory;
use Renesans\WebDav\Exceptions\AccessDeniedException;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\Exceptions\PayloadTooLargeException;
use Renesans\WebDav\Exceptions\UnsupportedMediaTypeException;
use RuntimeException;
use SplFileInfo;
use Throwable;

final class LocalDavBackend implements AtomicDavBackendInterface
{
    private const array RESERVED_PREFIXES = [
        '.renesans-write-',
        '.renesans-replace-',
        '.renesans-transfer-',
    ];

    private const int STALE_TEMPORARY_SECONDS = 3600;

    private const int WRITE_CHUNK_BYTES = 65536;

    private readonly string $root;

    private readonly StreamFactory $streams;

    private readonly ?int $maxUploadBytes;

    public function __construct(
        string $root,
        bool $createRoot = true,
        ?int $maxUploadBytes = null,
    ) {
        if (\trim($root) === '' || \str_contains($root, "\0")) {
            throw new InvalidArgumentException('Root directory must be a valid path');
        }

        if ($maxUploadBytes !== null && $maxUploadBytes < 1) {
            throw new InvalidArgumentException('Maximum upload size must be positive');
        }

        $this->maxUploadBytes = $maxUploadBytes;

        if (!\is_dir($root)) {
            if (!$createRoot) {
                throw new InvalidArgumentException('Root directory does not exist: ' . $root);
            }

            if (!self::quietBool(static fn (): bool => \mkdir($root, 0755, true)) && !\is_dir($root)) {
                throw new RuntimeException('Unable to create root directory: ' . $root);
            }
        }

        $real = \realpath($root);

        if ($real === false) {
            throw new RuntimeException('Unable to resolve root directory: ' . $root);
        }

        $this->root = $real === \DIRECTORY_SEPARATOR ? $real : \rtrim($real, \DIRECTORY_SEPARATOR);
        $this->streams = new StreamFactory();
        $this->cleanupStaleTemporaries($this->root, false);
    }

    public static function isReservedName(string $name): bool
    {
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (\str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function stat(string $path): ?DavResource
    {
        $normalized = PathNormalizer::normalize($path);

        try {
            $real = $this->resolveExisting($normalized);
        } catch (NotFoundException) {
            return null;
        }

        return $this->resourceFor($normalized, $real);
    }

    public function list(string $path): array
    {
        $normalized = PathNormalizer::normalize($path);
        $real = $this->resolveExisting($normalized);

        if (!\is_dir($real)) {
            throw new ConflictException('Cannot list a non-collection resource');
        }

        $names = self::quietMixed(static fn (): array|false => \scandir($real));

        if (!\is_array($names)) {
            throw new RuntimeException('Unable to list directory: ' . $normalized);
        }

        $resources = [];
        $staleThreshold = \time() - self::STALE_TEMPORARY_SECONDS;

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            if (self::isReservedName($name)) {
                $reservedPath = $real === \DIRECTORY_SEPARATOR ? \DIRECTORY_SEPARATOR . $name : $real . \DIRECTORY_SEPARATOR . $name;
                $modified = self::quietIntOrFalse(static fn (): int|false => \filemtime($reservedPath));

                if ($modified !== false && $modified <= $staleThreshold && !\is_link($reservedPath)) {
                    self::quietBool(static fn (): bool => \unlink($reservedPath));
                }

                continue;
            }

            $child = $normalized === '/' ? '/' . $name : $normalized . '/' . $name;
            $childReal = $real === \DIRECTORY_SEPARATOR
                ? \DIRECTORY_SEPARATOR . $name
                : $real . \DIRECTORY_SEPARATOR . $name;

            if (\is_link($childReal)) {
                continue;
            }

            $resources[] = $this->resourceFor($child, $childReal);
        }

        \usort(
            $resources,
            static fn (DavResource $left, DavResource $right): int => \strcmp($left->path, $right->path),
        );

        return $resources;
    }

    public function read(string $path): StreamInterface
    {
        $normalized = PathNormalizer::normalize($path);
        $real = $this->resolveExisting($normalized);

        if (\is_dir($real)) {
            throw new UnsupportedMediaTypeException('Cannot read a collection as a file');
        }

        $handle = $this->openNoFollow($real);

        return $this->streams->createStreamFromResource($handle);
    }

    public function write(string $path, StreamInterface $content): void
    {
        $normalized = PathNormalizer::normalize($path);

        if ($normalized === '/') {
            throw new ConflictException('Operation is not allowed on the root collection');
        }

        [$parentReal, $target] = $this->resolveTarget($normalized);

        if (\is_dir($target)) {
            throw new ConflictException('Path is a collection');
        }

        $temporary = $parentReal . '/.renesans-write-' . \bin2hex(\random_bytes(16));
        $handle = self::quietMixed(static fn (): mixed => \fopen($temporary, 'xb'));

        if (!\is_resource($handle)) {
            throw new RuntimeException('Unable to write temporary file');
        }

        if ($content->isSeekable()) {
            $content->rewind();
        }

        try {
            $written = 0;

            while (!$content->eof()) {
                $chunk = $content->read(self::WRITE_CHUNK_BYTES);

                if ($chunk === '') {
                    break;
                }

                $written += \strlen($chunk);

                if ($this->maxUploadBytes !== null && $written > $this->maxUploadBytes) {
                    throw new PayloadTooLargeException('Upload exceeds the configured maximum size');
                }

                $offset = 0;
                $length = \strlen($chunk);

                while ($offset < $length) {
                    $count = self::quietMixed(static fn (): mixed => \fwrite($handle, \substr($chunk, $offset)));

                    if (!\is_int($count) || $count === 0) {
                        throw new RuntimeException('Unable to write temporary file');
                    }

                    $offset += $count;
                }
            }

            \fflush($handle);
            \fclose($handle);
            $handle = null;
            $this->assertParentPath($temporary, $parentReal);
            $this->assertNoSymlinks($normalized);

            if (!self::quietBool(static fn (): bool => \rename($temporary, $target))) {
                throw new RuntimeException('Unable to replace target file');
            }

            $temporary = '';
        } finally {
            if (\is_resource($handle)) {
                \fclose($handle);
            }

            if ($temporary !== '' && (\is_file($temporary) || \is_link($temporary))) {
                self::quietBool(static fn (): bool => \unlink($temporary));
            }
        }
    }

    public function createCollection(string $path): void
    {
        $normalized = PathNormalizer::normalize($path);

        if ($normalized === '/') {
            throw new ConflictException('Resource already exists');
        }

        [$parentReal, $target] = $this->resolveTarget($normalized);

        if (\file_exists($target) || \is_link($target)) {
            throw new ConflictException('Resource already exists');
        }

        if (!\is_dir($parentReal)) {
            throw new ConflictException('Parent collection does not exist');
        }

        $this->assertParentPath($target, $parentReal);

        if (!self::quietBool(static fn (): bool => \mkdir($target, 0755)) && !\is_dir($target)) {
            throw new ConflictException('Unable to create collection');
        }
    }

    public function delete(string $path): void
    {
        $normalized = PathNormalizer::normalize($path);

        if ($normalized === '/') {
            throw new ConflictException('Operation is not allowed on the root collection');
        }

        $this->assertNoSymlinks($normalized);
        $real = $this->resolveExisting($normalized);
        $this->deleteAbsolute($real);
    }

    public function copy(string $source, string $destination, bool $deep = true): void
    {
        $source = PathNormalizer::normalize($source);
        $destination = PathNormalizer::normalize($destination);

        if ($destination === '/') {
            throw new ConflictException('Operation is not allowed on the root collection');
        }

        if ($source === $destination) {
            throw new ConflictException('Source and destination are the same');
        }

        if (PathNormalizer::isDescendant($destination, $source)) {
            throw new ConflictException('Cannot copy a resource into itself');
        }

        $this->assertNoSymlinks($source);
        $sourceReal = $this->resolveExisting($source);
        [$parentReal, $target] = $this->resolveTarget($destination);

        if (\file_exists($target) || \is_link($target)) {
            throw new ConflictException('Destination already exists');
        }

        if (!\is_dir($parentReal)) {
            throw new ConflictException('Parent collection does not exist');
        }

        try {
            $this->copyAbsolute($sourceReal, $target, $deep);
        } catch (Throwable $exception) {
            if ($this->pathExists($target)) {
                try {
                    $this->deleteAbsolute($target);
                } catch (Throwable) {
                    \error_clear_last();
                }
            }

            throw $exception;
        }
    }

    public function move(string $source, string $destination): void
    {
        $source = PathNormalizer::normalize($source);
        $destination = PathNormalizer::normalize($destination);

        if ($source === '/' || $destination === '/') {
            throw new ConflictException('Operation is not allowed on the root collection');
        }

        if ($source === $destination) {
            throw new ConflictException('Source and destination are the same');
        }

        if (PathNormalizer::isDescendant($destination, $source)) {
            throw new ConflictException('Cannot move a resource into itself');
        }

        $this->assertNoSymlinks($source);
        $sourceReal = $this->resolveExisting($source);
        [$parentReal, $target] = $this->resolveTarget($destination);

        if (\file_exists($target) || \is_link($target)) {
            throw new ConflictException('Destination already exists');
        }

        if (!\is_dir($parentReal)) {
            throw new ConflictException('Parent collection does not exist');
        }

        if (self::quietBool(static fn (): bool => \rename($sourceReal, $target))) {
            return;
        }

        $this->copy($source, $destination, true);

        try {
            $this->delete($source);
        } catch (Throwable $exception) {
            try {
                $this->delete($destination);
            } catch (Throwable) {
                \error_clear_last();
            }

            throw $exception;
        }
    }

    public function replace(string $source, string $destination): void
    {
        $source = PathNormalizer::normalize($source);
        $destination = PathNormalizer::normalize($destination);

        if ($source === '/' || $destination === '/') {
            throw new ConflictException('Operation is not allowed on the root collection');
        }

        if ($source === $destination) {
            throw new ConflictException('Source and destination are the same');
        }

        if (
            PathNormalizer::isDescendant($destination, $source)
            || PathNormalizer::isDescendant($source, $destination)
        ) {
            throw new ConflictException('Cannot replace a resource with its descendant');
        }

        $this->assertNoSymlinks($source);
        $sourceReal = $this->resolveExisting($source);
        [$parentReal, $target] = $this->resolveTarget($destination);
        $targetExists = \file_exists($target);
        $sourceIsDirectory = \is_dir($sourceReal);

        if (!$targetExists || (!$sourceIsDirectory && \is_file($target))) {
            if (self::quietBool(static fn (): bool => \rename($sourceReal, $target))) {
                $this->verifyReplacement($sourceReal, $target);

                return;
            }
        }

        if (!$targetExists) {
            throw new RuntimeException('Unable to replace destination atomically');
        }

        $backup = $parentReal . '/.renesans-replace-' . \bin2hex(\random_bytes(16));

        if (!self::quietBool(static fn (): bool => \rename($target, $backup))) {
            throw new RuntimeException('Unable to prepare destination backup');
        }

        \clearstatcache(true, $backup);

        if (!\file_exists($backup)) {
            throw new RuntimeException('Destination backup verification failed');
        }

        try {
            if (!self::quietBool(static fn (): bool => \rename($sourceReal, $target))) {
                throw new RuntimeException('Unable to commit destination replacement');
            }

            $this->verifyReplacement($sourceReal, $target);
        } catch (Throwable $exception) {
            if (!\file_exists($target) && \file_exists($backup)) {
                self::quietBool(static fn (): bool => \rename($backup, $target));
            }

            throw $exception;
        }

        try {
            $this->deleteAbsolute($backup);
        } catch (Throwable) {
            \error_clear_last();
        }
    }

    private function copyAbsolute(string $source, string $target, bool $deep): void
    {
        if (\is_link($source)) {
            throw new AccessDeniedException('Symbolic links are not supported');
        }

        if (!\is_dir($source)) {
            if (!self::quietBool(static fn (): bool => \copy($source, $target))) {
                throw new RuntimeException('Unable to copy file');
            }

            $modified = self::quietIntOrFalse(static fn (): int|false => \filemtime($source));

            if ($modified !== false) {
                self::quietBool(static fn (): bool => \touch($target, $modified));
            }

            return;
        }

        if (!self::quietBool(static fn (): bool => \mkdir($target, 0755)) && !\is_dir($target)) {
            throw new RuntimeException('Unable to create destination collection');
        }

        $modified = self::quietIntOrFalse(static fn (): int|false => \filemtime($source));

        if ($modified !== false) {
            self::quietBool(static fn (): bool => \touch($target, $modified));
        }

        if (!$deep) {
            return;
        }

        $items = new FilesystemIterator($source, FilesystemIterator::SKIP_DOTS);

        foreach ($items as $item) {
            if (!$item instanceof SplFileInfo || $item->isLink()) {
                continue;
            }

            if (\is_dir($source)) {
                $childName = $item->getFilename();

                if (self::isReservedName($childName)) {
                    continue;
                }

                $this->copyAbsolute(
                    $source . \DIRECTORY_SEPARATOR . $childName,
                    $target . \DIRECTORY_SEPARATOR . $childName,
                    true,
                );
            }
        }
    }

    private function deleteAbsolute(string $path): void
    {
        if (\is_link($path) || !\is_dir($path)) {
            if (!self::quietBool(static fn (): bool => \unlink($path)) && $this->pathExists($path)) {
                throw new RuntimeException('Unable to delete file');
            }

            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }

            $pathname = $item->getPathname();

            if ($item->isLink() || !$item->isDir()) {
                if (!self::quietBool(static fn (): bool => \unlink($pathname))) {
                    throw new RuntimeException('Unable to delete path');
                }

                continue;
            }

            if (!self::quietBool(static fn (): bool => \rmdir($pathname))) {
                throw new RuntimeException('Unable to delete directory');
            }
        }

        if (!self::quietBool(static fn (): bool => \rmdir($path))) {
            throw new RuntimeException('Unable to delete directory');
        }
    }

    private function resourceFor(string $normalized, string $real): DavResource
    {
        $basename = PathNormalizer::basename($normalized);
        $stat = self::quietMixed(static fn (): array|false => \stat($real));

        if (\is_array($stat) && ($stat['mode'] & 0170000) === 0040000) {
            $modified = $stat['mtime'];

            return new DavResource(
                path: $normalized,
                type: ResourceType::Collection,
                contentLength: null,
                contentType: null,
                etag: null,
                lastModified: new DateTimeImmutable('@' . $modified),
                displayName: $basename,
            );
        }

        if (!\is_array($stat)) {
            $size = self::quietIntOrFalse(static fn (): int|false => \filesize($real));
            $modified = self::quietIntOrFalse(static fn (): int|false => \filemtime($real));

            return new DavResource(
                path: $normalized,
                type: ResourceType::File,
                contentLength: $size === false ? null : $size,
                contentType: 'application/octet-stream',
                etag: null,
                lastModified: $modified === false ? null : new DateTimeImmutable('@' . $modified),
                displayName: $basename,
            );
        }

        $etag = \md5(
            $stat['dev'] . ':' . $stat['ino'] . ':' . $stat['size'] . ':' . $stat['mtime'] . ':' . $stat['ctime'],
        );

        return new DavResource(
            path: $normalized,
            type: ResourceType::File,
            contentLength: $stat['size'],
            contentType: 'application/octet-stream',
            etag: $etag,
            lastModified: new DateTimeImmutable('@' . $stat['mtime']),
            displayName: $basename,
        );
    }

    private function resolveExisting(string $normalized): string
    {
        if ($normalized === '/') {
            return $this->root;
        }

        $this->assertNoSymlinks($normalized);
        $absolute = $this->absolute($normalized);
        $real = \realpath($absolute);

        if ($real === false) {
            throw new NotFoundException('Resource not found: ' . $normalized);
        }

        if (!$this->contains($real)) {
            throw new AccessDeniedException('Path escapes root directory');
        }

        return $real;
    }

    /**
     * @return array{string, string}
     */
    private function resolveTarget(string $normalized): array
    {
        $parent = PathNormalizer::parent($normalized);

        if ($parent === null) {
            throw new ConflictException('Destination parent does not exist');
        }

        $this->assertNoSymlinks($normalized);

        try {
            $parentReal = $this->resolveExisting($parent);
        } catch (NotFoundException) {
            throw new ConflictException('Parent collection does not exist');
        }

        if (!\is_dir($parentReal)) {
            throw new ConflictException('Parent is not a collection');
        }

        $target = $parentReal === \DIRECTORY_SEPARATOR
            ? \DIRECTORY_SEPARATOR . PathNormalizer::basename($normalized)
            : $parentReal . \DIRECTORY_SEPARATOR . PathNormalizer::basename($normalized);

        return [$parentReal, $target];
    }

    private function assertNoSymlinks(string $normalized): void
    {
        if ($normalized === '/') {
            return;
        }

        $current = $this->root;

        foreach (\explode('/', \trim($normalized, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }

            $current = $current === \DIRECTORY_SEPARATOR
                ? \DIRECTORY_SEPARATOR . $segment
                : $current . \DIRECTORY_SEPARATOR . $segment;

            if (\is_link($current)) {
                throw new AccessDeniedException('Symbolic links are not supported');
            }
        }
    }

    private function assertParentPath(string $path, string $expectedParent): void
    {
        $parent = \dirname($path);
        $real = \realpath($parent);

        if ($real === false || $real !== $expectedParent || \is_link($parent)) {
            throw new AccessDeniedException('Parent directory changed during operation');
        }
    }

    /**
     * @return resource
     */
    private function openNoFollow(string $path)
    {
        $lstat = self::quietMixed(static fn (): array|false => \lstat($path));

        if (!\is_array($lstat) || ($lstat['mode'] & 0170000) === 0120000) {
            throw new AccessDeniedException('Symbolic links are not supported');
        }

        $handle = self::quietMixed(static fn (): mixed => \fopen($path, 'rb'));

        if (!\is_resource($handle)) {
            throw new NotFoundException('Unable to open file for reading');
        }

        $stat = \fstat($handle);
        $lstat = self::quietMixed(static fn (): array|false => \lstat($path));

        if (
            !\is_array($stat)
            || !\is_array($lstat)
            || ($lstat['mode'] & 0170000) === 0120000
            || $stat['dev'] !== $lstat['dev']
            || $stat['ino'] !== $lstat['ino']
        ) {
            \fclose($handle);

            throw new AccessDeniedException('File changed during open');
        }

        return $handle;
    }

    private function cleanupStaleTemporaries(string $directory, bool $recursive): void
    {
        $names = self::quietMixed(static fn (): array|false => \scandir($directory));

        if (!\is_array($names)) {
            return;
        }

        $threshold = \time() - self::STALE_TEMPORARY_SECONDS;

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $directory === \DIRECTORY_SEPARATOR ? \DIRECTORY_SEPARATOR . $name : $directory . \DIRECTORY_SEPARATOR . $name;

            if (\is_link($path)) {
                continue;
            }

            if (\is_dir($path)) {
                if ($recursive) {
                    $this->cleanupStaleTemporaries($path, true);
                }

                continue;
            }

            if (!self::isReservedName($name)) {
                continue;
            }

            $modified = self::quietIntOrFalse(static fn (): int|false => \filemtime($path));

            if ($modified !== false && $modified <= $threshold) {
                self::quietBool(static fn (): bool => \unlink($path));
            }
        }
    }

    private function absolute(string $normalized): string
    {
        if ($normalized === '/') {
            return $this->root;
        }

        if ($this->root === \DIRECTORY_SEPARATOR) {
            return $normalized;
        }

        return $this->root . $normalized;
    }

    private function contains(string $path): bool
    {
        if ($this->root === \DIRECTORY_SEPARATOR) {
            return \str_starts_with($path, \DIRECTORY_SEPARATOR);
        }

        return $path === $this->root || \str_starts_with($path, $this->root . \DIRECTORY_SEPARATOR);
    }

    private function verifyReplacement(string $source, string $target): void
    {
        \clearstatcache(true, $source);
        \clearstatcache(true, $target);

        if (!\file_exists($target) || \file_exists($source)) {
            throw new RuntimeException('Destination commit verification failed');
        }
    }

    private function pathExists(string $path): bool
    {
        return \file_exists($path) || \is_link($path);
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        $result = self::quietMixed($operation);

        return \is_int($result) ? $result : false;
    }

    private static function quietBool(callable $operation): bool
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            return (bool) $operation();
        } finally {
            \restore_error_handler();
        }
    }

    private static function quietMixed(callable $operation): mixed
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            \restore_error_handler();
        }
    }
}
