<?php

declare(strict_types=1);

namespace Renesans\Filesystem;

use DateTimeInterface;
use Psr\Http\Message\StreamInterface;

interface FilesystemInterface
{
    public function read(string $path): StreamInterface;

    public function get(string $path): string;

    /**
     * @param array<string, mixed> $options
     */
    public function put(string $path, string|StreamInterface $contents, array $options = []): void;

    /**
     * @param array<string, mixed> $options
     */
    public function writeStream(string $path, StreamInterface $stream, array $options = []): void;

    /**
     * @param array<string, mixed> $options
     */
    public function putFile(string $path, string $sourcePath, array $options = []): void;

    public function exists(string $path): bool;

    public function missing(string $path): bool;

    /**
     * @param string|list<string> $paths
     */
    public function delete(string|array $paths): bool;

    public function deleteDirectory(string $directory): bool;

    public function size(string $path): int;

    public function lastModified(string $path): int;

    public function mimeType(string $path): ?string;

    public function url(string $path, ?int $ttl = null): string;

    public function temporaryUrl(string $path, DateTimeInterface|int $expires): string;

    /**
     * @return iterable<FileMetadata>
     */
    public function listContents(string $directory = '', bool $recursive = false): iterable;

    public function makeDirectory(string $path): bool;

    /**
     * @param array<string, mixed> $options
     */
    public function copy(string $source, string $destination, array $options = []): void;

    /**
     * @param array<string, mixed> $options
     */
    public function move(string $source, string $destination, array $options = []): void;

    public function path(string $path): string;
}
