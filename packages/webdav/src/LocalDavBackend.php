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
use Renesans\WebDav\Exceptions\UnsupportedMediaTypeException;
use RuntimeException;
use SplFileInfo;
use Throwable;

final class LocalDavBackend implements AtomicDavBackendInterface
{
    private readonly string $root;

    private readonly StreamFactory $streams;

    public function __construct(
        string $root,
        bool $createRoot = true,
    ) {
        if (\trim($root) === '' || \str_contains($root, "\0")) {
            throw new InvalidArgumentException('Root directory must be a valid path');
        }

        if (!\is_dir($root)) {
            if (!$createRoot) {
                throw new InvalidArgumentException('Root directory does not exist: ' . $root);
            }

            if (!@\mkdir($root, 0755, true) && !\is_dir($root)) {
                throw new RuntimeException('Unable to create root directory: ' . $root);
            }
        }

        $real = \realpath($root);

        if ($real === false) {
            throw new RuntimeException('Unable to resolve root directory: ' . $root);
        }

        $this->root = $real === \DIRECTORY_SEPARATOR ? $real : \rtrim($real, \DIRECTORY_SEPARATOR);
        $this->streams = new StreamFactory();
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

        $names = @\scandir($real);

        if ($names === false) {
            throw new RuntimeException('Unable to list directory: ' . $normalized);
        }

        $resources = [];

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $child = PathNormalizer::join($normalized, $name);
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

        $handle = @\fopen($real, 'rb');

        if ($handle === false) {
            throw new NotFoundException('Unable to open file for reading');
        }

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

        if ($content->isSeekable()) {
            $content->rewind();
        }

        try {
            if (@\file_put_contents($temporary, $content->getContents(), \LOCK_EX) === false) {
                throw new RuntimeException('Unable to write temporary file');
            }

            if (!@\rename($temporary, $target)) {
                throw new RuntimeException('Unable to replace target file');
            }

            $temporary = '';
        } finally {
            if ($temporary !== '' && \is_file($temporary)) {
                @\unlink($temporary);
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

        if (!@\mkdir($target, 0755) && !\is_dir($target)) {
            throw new ConflictException('Unable to create collection');
        }
    }

    public function delete(string $path): void
    {
        $normalized = PathNormalizer::normalize($path);

        if ($normalized === '/') {
            throw new ConflictException('Operation is not allowed on the root collection');
        }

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
            if (\file_exists($target)) {
                try {
                    $this->deleteAbsolute($target);
                } catch (Throwable) {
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

        $sourceReal = $this->resolveExisting($source);
        [$parentReal, $target] = $this->resolveTarget($destination);

        if (\file_exists($target) || \is_link($target)) {
            throw new ConflictException('Destination already exists');
        }

        if (!\is_dir($parentReal)) {
            throw new ConflictException('Parent collection does not exist');
        }

        if (@\rename($sourceReal, $target)) {
            return;
        }

        $this->copy($source, $destination, true);

        try {
            $this->delete($source);
        } catch (Throwable $exception) {
            try {
                $this->delete($destination);
            } catch (Throwable) {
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

        $sourceReal = $this->resolveExisting($source);
        [$parentReal, $target] = $this->resolveTarget($destination);
        $targetExists = \file_exists($target);
        $sourceIsDirectory = \is_dir($sourceReal);

        if (!$targetExists || (!$sourceIsDirectory && \is_file($target))) {
            if (@\rename($sourceReal, $target)) {
                $this->verifyReplacement($sourceReal, $target);

                return;
            }
        }

        if (!$targetExists) {
            throw new RuntimeException('Unable to replace destination atomically');
        }

        $backup = $parentReal . '/.renesans-replace-' . \bin2hex(\random_bytes(16));

        if (!@\rename($target, $backup)) {
            throw new RuntimeException('Unable to prepare destination backup');
        }

        \clearstatcache(true, $backup);

        if (!\file_exists($backup)) {
            throw new RuntimeException('Destination backup verification failed');
        }

        try {
            if (!@\rename($sourceReal, $target)) {
                throw new RuntimeException('Unable to commit destination replacement');
            }

            $this->verifyReplacement($sourceReal, $target);
        } catch (Throwable $exception) {
            if (!\file_exists($target) && \file_exists($backup)) {
                @\rename($backup, $target);
            }

            throw $exception;
        }

        try {
            $this->deleteAbsolute($backup);
        } catch (Throwable) {
        }
    }

    private function copyAbsolute(string $source, string $target, bool $deep): void
    {
        if (\is_link($source)) {
            throw new AccessDeniedException('Symbolic links are not supported');
        }

        if (!\is_dir($source)) {
            if (!@\copy($source, $target)) {
                throw new RuntimeException('Unable to copy file');
            }

            $modified = @\filemtime($source);

            if ($modified !== false) {
                @\touch($target, $modified);
            }

            return;
        }

        if (!@\mkdir($target, 0755) && !\is_dir($target)) {
            throw new RuntimeException('Unable to create destination collection');
        }

        $modified = @\filemtime($source);

        if ($modified !== false) {
            @\touch($target, $modified);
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
            if (!@\unlink($path) && (\file_exists($path) || \is_link($path))) {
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
                if (!@\unlink($pathname)) {
                    throw new RuntimeException('Unable to delete path');
                }

                continue;
            }

            if (!@\rmdir($pathname)) {
                throw new RuntimeException('Unable to delete directory');
            }
        }

        if (!@\rmdir($path)) {
            throw new RuntimeException('Unable to delete directory');
        }
    }

    private function resourceFor(string $normalized, string $real): DavResource
    {
        $basename = PathNormalizer::basename($normalized);

        if (\is_dir($real)) {
            $modified = @\filemtime($real);

            return new DavResource(
                path: $normalized,
                type: ResourceType::Collection,
                contentLength: null,
                contentType: null,
                etag: null,
                lastModified: $modified === false ? null : new DateTimeImmutable('@' . $modified),
                displayName: $basename,
            );
        }

        $size = @\filesize($real);
        $modified = @\filemtime($real);
        $etag = @\md5_file($real);

        return new DavResource(
            path: $normalized,
            type: ResourceType::File,
            contentLength: $size === false ? null : $size,
            contentType: 'application/octet-stream',
            etag: $etag === false ? null : $etag,
            lastModified: $modified === false ? null : new DateTimeImmutable('@' . $modified),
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
}
