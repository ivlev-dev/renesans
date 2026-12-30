<?php

declare(strict_types=1);

namespace Renesans\Filesystem;

use DateTimeInterface;
use finfo;
use FilesystemIterator;
use Psr\Http\Message\StreamInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Renesans\Filesystem\Exception\FilesystemException;
use Renesans\Filesystem\Exception\FileNotFoundException;
use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Exception\InvalidPathException;
use Renesans\Filesystem\Exception\UnableToDeleteFileException;
use Renesans\Filesystem\Exception\UnableToReadFileException;
use Renesans\Filesystem\Exception\UnableToWriteFileException;
use Renesans\Filesystem\Internal\Expiration;
use Renesans\Http\Message\StreamFactory;
use SplFileInfo;
use Throwable;

final class LocalFilesystem implements FilesystemInterface, ExclusiveFilesystemInterface
{
    private const MIME_CACHE_LIMIT = 1024;

    private readonly string $root;

    private readonly string $rootPrefix;

    private readonly string $normalizedBaseUrl;

    private readonly StreamFactory $streams;

    private ?finfo $finfo = null;

    /** @var array<string, array{int, int, int, ?string}> */
    private array $mimeCache = [];

    public function __construct(
        string $root,
        ?string $baseUrl = null,
        private readonly ?UrlSigner $signer = null,
        private readonly int $filePermissions = 0644,
        private readonly int $directoryPermissions = 0755,
        bool $createRoot = true,
    ) {
        if (trim($root) === '') {
            throw new InvalidConfigurationException('Root directory must not be empty');
        }

        if ($filePermissions < 0 || $directoryPermissions < 0) {
            throw new InvalidConfigurationException('Permissions must be non-negative');
        }

        if (!is_dir($root)) {
            if (!$createRoot) {
                throw new InvalidConfigurationException('Root directory does not exist: ' . $root);
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@mkdir($root, $directoryPermissions, true) && !is_dir($root)) {
                throw new InvalidConfigurationException('Unable to create root directory: ' . $root);
            }
        }

        $real = realpath($root);
        if ($real === false) {
            throw new InvalidConfigurationException('Unable to resolve root directory: ' . $root);
        }

        $this->root = $real === DIRECTORY_SEPARATOR ? DIRECTORY_SEPARATOR : rtrim($real, DIRECTORY_SEPARATOR);
        $this->rootPrefix = $this->root === DIRECTORY_SEPARATOR ? DIRECTORY_SEPARATOR : $this->root . DIRECTORY_SEPARATOR;
        $this->normalizedBaseUrl = $baseUrl === null ? '' : rtrim($baseUrl, '/');
        $this->streams = new StreamFactory();
    }

    public function read(string $path): StreamInterface
    {
        $real = $this->resolveExisting($path);
        if (is_dir($real)) {
            throw new UnableToReadFileException('Cannot read directory as file: ' . $path);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @fopen($real, 'rb');
        if ($handle === false) {
            throw new UnableToReadFileException('Unable to open file for reading: ' . $path);
        }

        return $this->streams->createStreamFromResource($handle);
    }

    public function get(string $path): string
    {
        $real = $this->resolveExisting($path);
        if (is_dir($real)) {
            throw new UnableToReadFileException('Cannot read directory as file: ' . $path);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $contents = @file_get_contents($real);
        if ($contents === false) {
            throw new UnableToReadFileException('Unable to read file: ' . $path);
        }

        return $contents;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function put(string $path, string|StreamInterface $contents, array $options = []): void
    {
        $target = $this->resolveForWrite($path);
        $mode = $this->resolveFileMode($options);
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $temp = @tempnam(dirname($target), '.renesans-');
        if ($temp === false) {
            throw new UnableToWriteFileException('Unable to create temporary file for: ' . $path);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @fopen($temp, 'wb');
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if ($handle === false) {
            @unlink($temp);
            throw new UnableToWriteFileException('Unable to open temporary file for: ' . $path);
        }

        try {
            $this->writeToHandle($handle, $contents);
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if (!@fflush($handle)) {
                throw new UnableToWriteFileException('Unable to flush temporary file for: ' . $path);
            }
            fclose($handle);
            $handle = null;

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@chmod($temp, $mode)) {
                throw new UnableToWriteFileException('Unable to set permissions for: ' . $path);
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@rename($temp, $target)) {
                throw new UnableToWriteFileException('Unable to move temporary file into place: ' . $path);
            }
            $temp = null;
        } catch (Throwable $exception) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (file_exists($temp)) {
                @unlink($temp);
            }
            if ($exception instanceof FilesystemException) {
                throw $exception;
            }
            throw new UnableToWriteFileException('Unable to write file: ' . $path, 0, $exception);
        }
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
    public function writeStreamExclusive(string $path, StreamInterface $stream, array $options = []): bool
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $full = $this->absolute($normalized);

        if (file_exists($full) || is_link($full) || is_dir($full)) {
            return false;
        }

        if (!$stream->isReadable()) {
            throw new UnableToWriteFileException('Source stream is not readable');
        }

        $target = $this->resolveForWrite($path);
        $mode = $this->resolveFileMode($options);
        $handle = self::quietMixed(fn (): mixed => fopen($target, 'xb'));

        if ($handle === false) {
            if (file_exists($target) || is_link($target)) {
                return false;
            }

            throw new UnableToWriteFileException('Unable to open file for exclusive write: ' . $path);
        }

        try {
            $this->writeToHandle($handle, $stream);

            if (!self::quietBool(fn (): bool => fflush($handle))) {
                throw new UnableToWriteFileException('Unable to flush file for: ' . $path);
            }

            fclose($handle);
            $handle = null;

            if (!self::quietBool(fn (): bool => chmod($target, $mode))) {
                throw new UnableToWriteFileException('Unable to set permissions for: ' . $path);
            }

            return true;
        } catch (Throwable $exception) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            self::quietBool(fn (): bool => unlink($target));

            if ($exception instanceof FilesystemException) {
                throw $exception;
            }

            throw new UnableToWriteFileException('Unable to write file: ' . $path, 0, $exception);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    public function putFile(string $path, string $sourcePath, array $options = []): void
    {
        if ($sourcePath === '' || !is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new FileNotFoundException('Source file not found: ' . $sourcePath);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @fopen($sourcePath, 'rb');
        if ($handle === false) {
            throw new UnableToReadFileException('Unable to open source file: ' . $sourcePath);
        }

        try {
            $stream = $this->streams->createStreamFromResource($handle);
            $this->put($path, $stream, $options);
            $stream->close();
        } catch (Throwable $exception) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            throw $exception;
        }
    }

    public function exists(string $path): bool
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $full = $this->absolute($normalized);

        $real = realpath($full);
        if ($real === false) {
            return false;
        }

        if (!$this->contains($real)) {
            throw new InvalidPathException('Path escapes filesystem root: ' . $path);
        }

        return true;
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
            $full = $this->absolute($normalized);

            if (is_link($full)) {
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                if (!@unlink($full)) {
                    throw new UnableToDeleteFileException('Unable to delete path: ' . $path);
                }
                continue;
            }

            if (!file_exists($full)) {
                $result = false;
                continue;
            }

            $real = realpath($full);
            if ($real === false) {
                $result = false;
                continue;
            }

            if (!$this->contains($real)) {
                throw new InvalidPathException('Path escapes filesystem root: ' . $path);
            }

            if (is_dir($real)) {
                if (!$this->deleteDirectory($normalized)) {
                    $result = false;
                }
                continue;
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@unlink($real)) {
                throw new UnableToDeleteFileException('Unable to delete file: ' . $path);
            }
        }

        return $result;
    }

    public function deleteDirectory(string $directory): bool
    {
        $normalized = PathNormalizer::normalize($directory);
        if ($normalized === '') {
            throw new InvalidPathException('Root directory cannot be deleted');
        }

        $full = $this->absolute($normalized);
        if (!file_exists($full) && !is_link($full)) {
            return false;
        }

        if (is_link($full)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@unlink($full)) {
                throw new UnableToDeleteFileException('Unable to delete symlink: ' . $directory);
            }

            return true;
        }

        $real = realpath($full);
        if ($real === false) {
            return false;
        }

        if (!$this->contains($real)) {
            throw new InvalidPathException('Path escapes filesystem root: ' . $directory);
        }

        if (!is_dir($real)) {
            return $this->delete($normalized);
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }

            $pathname = $item->getPathname();
            if ($item->isLink() || !$item->isDir()) {
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                if (!@unlink($pathname)) {
                    throw new UnableToDeleteFileException('Unable to delete path: ' . $pathname);
                }
                continue;
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@rmdir($pathname)) {
                throw new UnableToDeleteFileException('Unable to delete directory: ' . $pathname);
            }
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!@rmdir($real)) {
            throw new UnableToDeleteFileException('Unable to delete directory: ' . $directory);
        }

        return true;
    }

    public function size(string $path): int
    {
        $real = $this->resolveExisting($path);
        if (is_dir($real)) {
            throw new UnableToReadFileException('Cannot get size of directory: ' . $path);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $size = @filesize($real);
        if ($size === false) {
            throw new UnableToReadFileException('Unable to get file size: ' . $path);
        }

        return $size;
    }

    public function lastModified(string $path): int
    {
        $real = $this->resolveExisting($path);
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $modified = @filemtime($real);
        if ($modified === false) {
            throw new UnableToReadFileException('Unable to get last modified time: ' . $path);
        }

        return $modified;
    }

    public function mimeType(string $path): ?string
    {
        $real = $this->resolveExisting($path);
        if (is_dir($real)) {
            return null;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $stat = @stat($real);
        if ($stat === false) {
            $mime = $this->finfo()->file($real);

            return is_string($mime) && $mime !== '' ? $mime : null;
        }

        return $this->detectMimeType($real, (int) $stat['size'], (int) $stat['mtime'], (int) $stat['ctime']);
    }

    public function url(string $path, ?int $ttl = null): string
    {
        $normalized = PathNormalizer::normalizeFile($path);
        if ($ttl !== null) {
            return $this->temporaryUrl($normalized, $ttl);
        }

        return $this->normalizedBaseUrl . '/' . PathNormalizer::encodePath($normalized);
    }

    public function temporaryUrl(string $path, DateTimeInterface|int $expires): string
    {
        if ($this->signer === null) {
            throw new InvalidConfigurationException('Local temporary URLs require a configured UrlSigner');
        }

        $normalized = PathNormalizer::normalizeFile($path);
        $expiresAt = Expiration::toTimestamp($expires);

        return $this->signer->buildUrl($this->normalizedBaseUrl, $normalized, $expiresAt)->url;
    }

    public function listContents(string $directory = '', bool $recursive = false): iterable
    {
        $normalized = PathNormalizer::normalize($directory);
        $full = $normalized === '' ? $this->root : $this->absolute($normalized);

        if (!file_exists($full)) {
            throw new FileNotFoundException('Directory not found: ' . $directory);
        }

        $real = realpath($full);
        if ($real === false) {
            throw new FileNotFoundException('Directory not found: ' . $directory);
        }

        if (!$this->contains($real)) {
            throw new InvalidPathException('Path escapes filesystem root: ' . $directory);
        }

        if (!is_dir($real)) {
            throw new UnableToReadFileException('Path is not a directory: ' . $directory);
        }

        $items = [];
        $finfo = $this->finfo();

        if ($recursive) {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
            );
            foreach ($entries as $entry) {
                if (!$entry instanceof SplFileInfo) {
                    continue;
                }
                $metadata = $this->metadataFor($entry, $finfo);
                if ($metadata !== null) {
                    $items[] = $metadata;
                }
            }
        } else {
            $entries = new FilesystemIterator($real, FilesystemIterator::SKIP_DOTS);
            foreach ($entries as $entry) {
                if (!$entry instanceof SplFileInfo) {
                    continue;
                }
                $metadata = $this->metadataFor($entry, $finfo);
                if ($metadata !== null) {
                    $items[] = $metadata;
                }
            }
        }

        usort($items, static fn (FileMetadata $left, FileMetadata $right): int => strcmp($left->path, $right->path));

        return $items;
    }

    public function makeDirectory(string $path): bool
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return true;
        }

        $full = $this->absolute($normalized);
        $this->assertContainedAncestor($full);

        if (is_dir($full)) {
            return true;
        }

        if (file_exists($full) || is_link($full)) {
            throw new UnableToWriteFileException('Path already exists and is not a directory: ' . $path);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!@mkdir($full, $this->directoryPermissions, true) && !is_dir($full)) {
            throw new UnableToWriteFileException('Unable to create directory: ' . $path);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function copy(string $source, string $destination, array $options = []): void
    {
        $sourceReal = $this->resolveExisting($source);
        if (is_dir($sourceReal)) {
            throw new UnableToReadFileException('Cannot copy directory as file: ' . $source);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @fopen($sourceReal, 'rb');
        if ($handle === false) {
            throw new UnableToReadFileException('Unable to open source file: ' . $source);
        }

        try {
            $stream = $this->streams->createStreamFromResource($handle);
            $this->put($destination, $stream, $options);
            $stream->close();
        } catch (Throwable $exception) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    public function move(string $source, string $destination, array $options = []): void
    {
        $sourceReal = $this->resolveExisting($source);
        $normalizedDestination = PathNormalizer::normalizeFile($destination);
        $target = $this->absolute($normalizedDestination);
        $this->assertContainedAncestor($target);
        $parent = dirname($target);

        if (!is_dir($parent)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@mkdir($parent, $this->directoryPermissions, true) && !is_dir($parent)) {
                throw new UnableToWriteFileException('Unable to create destination directory: ' . $destination);
            }
        }

        $realParent = realpath($parent);
        if ($realParent === false || !$this->contains($realParent)) {
            throw new InvalidPathException('Path escapes filesystem root: ' . $destination);
        }

        if (is_dir($target) && !is_link($target)) {
            throw new UnableToWriteFileException('Cannot move file over directory: ' . $destination);
        }

        if ($sourceReal === $target) {
            return;
        }

        if (is_dir($sourceReal)) {
            if (str_starts_with($target . DIRECTORY_SEPARATOR, $sourceReal . DIRECTORY_SEPARATOR)) {
                throw new InvalidPathException('Cannot move directory into itself: ' . $destination);
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@rename($sourceReal, $target)) {
                throw new UnableToWriteFileException('Unable to move directory: ' . $source);
            }

            return;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (@rename($sourceReal, $target)) {
            return;
        }

        $this->copy($source, $destination, $options);
        try {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@unlink($sourceReal)) {
                throw new UnableToDeleteFileException('Unable to delete source file: ' . $source);
            }
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        } catch (Throwable $exception) {
            @unlink($target);
            throw $exception;
        }
    }

    public function path(string $path): string
    {
        return $this->absolute(PathNormalizer::normalize($path));
    }

    private function resolveExisting(string $path): string
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $real = realpath($this->absolute($normalized));
        if ($real === false) {
            throw new FileNotFoundException('File not found: ' . $path);
        }

        if (!$this->contains($real)) {
            throw new InvalidPathException('Path escapes filesystem root: ' . $path);
        }

        return $real;
    }

    private function resolveForWrite(string $path): string
    {
        $normalized = PathNormalizer::normalizeFile($path);
        $full = $this->absolute($normalized);
        $parent = dirname($full);

        $realAncestor = $this->assertContainedAncestor($parent);

        if (!is_dir($parent)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@mkdir($parent, $this->directoryPermissions, true) && !is_dir($parent)) {
                throw new UnableToWriteFileException('Unable to create directory for file: ' . $path);
            }
            $realParent = realpath($parent);
            if ($realParent === false || !$this->contains($realParent)) {
                throw new InvalidPathException('Path escapes filesystem root: ' . $path);
            }
        } elseif ($realAncestor === null || !$this->contains($realAncestor)) {
            $realParent = realpath($parent);
            if ($realParent === false || !$this->contains($realParent)) {
                throw new InvalidPathException('Path escapes filesystem root: ' . $path);
            }
        }

        if (is_dir($full) && !is_link($full)) {
            throw new UnableToWriteFileException('Cannot write file over directory: ' . $path);
        }

        return $full;
    }

    private function assertContainedAncestor(string $path): ?string
    {
        $current = $path;

        while (true) {
            if (file_exists($current) || is_link($current)) {
                break;
            }
            $parent = dirname($current);
            if ($parent === $current) {
                return null;
            }
            $current = $parent;
        }

        $real = realpath($current);
        if ($real === false || !$this->contains($real)) {
            throw new InvalidPathException('Path escapes filesystem root: ' . $path);
        }

        return $real;
    }

    private function absolute(string $normalized): string
    {
        if ($normalized === '') {
            return $this->root;
        }

        return $this->rootPrefix . $normalized;
    }

    private function contains(string $realPath): bool
    {
        if ($this->root === DIRECTORY_SEPARATOR) {
            return str_starts_with($realPath, DIRECTORY_SEPARATOR);
        }

        return $realPath === $this->root || str_starts_with($realPath, $this->rootPrefix);
    }

    /**
     * @param resource $handle
     */
    private function writeToHandle(mixed $handle, string|StreamInterface $contents): void
    {
        if (!is_resource($handle)) {
            throw new UnableToWriteFileException('Temporary file handle is not a resource');
        }

        if (is_string($contents)) {
            $this->writeString($handle, $contents);

            return;
        }

        if (!$contents->isReadable()) {
            throw new UnableToWriteFileException('Source stream is not readable');
        }

        if ($contents->isSeekable()) {
            $contents->rewind();
        }

        while (!$contents->eof()) {
            $chunk = $contents->read(8192);
            if ($chunk === '') {
                break;
            }
            $this->writeString($handle, $chunk);
        }
    }

    /**
     * @param resource $handle
     */
    private function writeString(mixed $handle, string $contents): void
    {
        if (!is_resource($handle)) {
            throw new UnableToWriteFileException('Temporary file handle is not a resource');
        }

        $offset = 0;
        $length = strlen($contents);

        while ($offset < $length) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @fwrite($handle, $offset === 0 ? $contents : substr($contents, $offset));
            if ($written === false || $written === 0) {
                throw new UnableToWriteFileException('Unable to write file contents');
            }
            $offset += $written;
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveFileMode(array $options): int
    {
        if (isset($options['permissions'])) {
            $permissions = $options['permissions'];
            if (!is_int($permissions) || $permissions < 0) {
                throw new InvalidConfigurationException('File permissions option must be a non-negative integer');
            }

            return $permissions;
        }

        if (isset($options['visibility'])) {
            $visibility = $options['visibility'];
            if ($visibility instanceof Visibility) {
                return $visibility === Visibility::Public ? 0644 : 0600;
            }
            if (is_string($visibility)) {
                if ($visibility === Visibility::Public->value) {
                    return 0644;
                }
                if ($visibility === Visibility::Private->value) {
                    return 0600;
                }
            }
            throw new InvalidConfigurationException('Invalid visibility option');
        }

        return $this->filePermissions;
    }

    private function metadataFor(SplFileInfo $entry, finfo $finfo): ?FileMetadata
    {
        if ($entry->isLink()) {
            return null;
        }

        $pathname = $entry->getPathname();
        $relative = PathNormalizer::normalize(substr($pathname, strlen($this->rootPrefix)));
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $stat = @stat($pathname);
        $modified = $stat === false ? false : (int) $stat['mtime'];
        $permissions = $stat === false ? false : (int) $stat['mode'];
        $visibility = $permissions !== false && ($permissions & 0004) !== 0 ? Visibility::Public : Visibility::Private;

        if ($entry->isDir()) {
            return new FileMetadata($relative, 0, $modified === false ? 0 : $modified, null, true, $visibility);
        }

        $size = $stat === false ? false : (int) $stat['size'];
        $mime = $stat === false
            ? $finfo->file($pathname)
            : $this->detectMimeType($pathname, (int) $stat['size'], (int) $stat['mtime'], (int) $stat['ctime']);

        return new FileMetadata(
            $relative,
            $size === false ? 0 : $size,
            $modified === false ? 0 : $modified,
            is_string($mime) && $mime !== '' ? $mime : null,
            false,
            $visibility,
        );
    }

    private function detectMimeType(string $pathname, int $size, int $mtime, int $ctime): ?string
    {
        $cached = $this->mimeCache[$pathname] ?? null;
        if ($cached !== null && $cached[0] === $size && $cached[1] === $mtime && $cached[2] === $ctime) {
            return $cached[3];
        }

        $mime = $this->finfo()->file($pathname);
        $value = is_string($mime) && $mime !== '' ? $mime : null;
        if (count($this->mimeCache) >= self::MIME_CACHE_LIMIT) {
            $this->mimeCache = [];
        }
        $this->mimeCache[$pathname] = [$size, $mtime, $ctime, $value];

        return $value;
    }

    private function finfo(): finfo
    {
        return $this->finfo ??= new finfo(FILEINFO_MIME_TYPE);
    }

    private static function quietBool(callable $operation): bool
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return (bool) $operation();
        } finally {
            restore_error_handler();
        }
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
