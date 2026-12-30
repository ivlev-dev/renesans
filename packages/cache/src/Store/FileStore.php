<?php

declare(strict_types=1);

namespace Renesans\Cache\Store;

use Renesans\Cache\Exception\CacheException;
use Renesans\Cache\Internal\ValueSerializer;
use Renesans\Coroutine\Coroutine;

use function Renesans\Coroutine\delay;

final class FileStore implements BatchStoreInterface, LockingStoreInterface
{
    private const DIRECTORY_MODE = 0700;

    private const FILE_MODE = 0600;

    private readonly string $directory;

    private readonly string $namespaceHash;

    private readonly string $extension;

    private readonly ValueSerializer $serializer;

    private const MAX_CACHED_PATHS = 512;

    /** @var array<string, string> */
    private array $paths = [];

    /**
     * @param array<array-key, mixed> $allowedClasses
     */
    public function __construct(
        string $directory,
        string $namespace = 'renesans',
        string $extension = '.cache',
        array $allowedClasses = [],
    ) {
        $normalized = rtrim($directory, '/\\');

        if ($normalized === '') {
            throw new CacheException('File cache directory must not be empty');
        }

        if ($extension === '' || preg_match('/^\.[A-Za-z0-9_.-]+$/D', $extension) !== 1 || str_contains($extension, '..')) {
            throw new CacheException('File cache extension must start with a dot and contain only [A-Za-z0-9_.-]');
        }

        $this->directory = $normalized;
        $this->namespaceHash = hash('sha256', $namespace);
        $this->extension = $extension;
        $this->serializer = new ValueSerializer($allowedClasses);

        $this->ensureDirectory();
    }

    public function get(string $key): ?CacheEntry
    {
        $path = $this->path($key);
        $contents = self::performFilesystemOperation(fn (): string|false => file_get_contents($path));

        if (!is_string($contents)) {
            if (!is_file($path)) {
                return null;
            }

            throw new CacheException(sprintf('Unable to read cache file: %s', $path));
        }

        $decoded = $this->serializer->decode($contents);
        $data = $decoded['value'];

        if (!$decoded['valid'] || !self::isValidPayload($data)) {
            $this->removeCacheFile($path);

            return null;
        }

        $expiresAt = $data['expiresAt'] === null ? null : (float) $data['expiresAt'];

        if ($expiresAt !== null && $expiresAt <= microtime(true)) {
            $this->removeCacheFile($path);

            return null;
        }

        return new CacheEntry($data['value'], $expiresAt);
    }

    public function set(string $key, mixed $value, ?float $expiresAt): void
    {
        $path = $this->path($key);

        if ($expiresAt !== null && $expiresAt <= microtime(true)) {
            if (is_file($path)) {
                $this->removeCacheFile($path, 'Unable to delete expired cache file: %s');
            }

            return;
        }

        try {
            $contents = $this->serializer->encode([
                'expiresAt' => $expiresAt,
                'value' => $value,
            ]);
        } catch (CacheException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new CacheException('Unable to serialize cache value', 0, $error);
        }

        $this->ensureDirectory(false);
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(8));

        try {
            $written = self::performFilesystemOperation(fn (): int|false => file_put_contents($temporary, $contents));

            if ($written !== strlen($contents)) {
                throw new CacheException(sprintf('Unable to write cache file: %s', $temporary));
            }

            $modeChanged = self::performFilesystemOperation(fn (): bool => chmod($temporary, self::FILE_MODE));

            if (!$modeChanged) {
                throw new CacheException(sprintf('Unable to set permissions on cache file: %s', $temporary));
            }

            $moved = self::performFilesystemOperation(fn (): bool => rename($temporary, $path));

            if (!$moved) {
                throw new CacheException(sprintf('Unable to move cache file into place: %s', $path));
            }
        } catch (\Throwable $error) {
            if (is_file($temporary)) {
                self::performFilesystemOperation(fn (): bool => unlink($temporary));
            }

            if ($error instanceof CacheException) {
                throw $error;
            }

            throw new CacheException(sprintf('Unable to write cache file: %s', $path), 0, $error);
        }
    }

    public function delete(string $key): bool
    {
        $path = $this->path($key);

        if (!is_file($path)) {
            return false;
        }

        $this->removeCacheFile($path);

        return true;
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheEntry>
     */
    public function getMany(array $keys): array
    {
        $entries = [];

        foreach ($keys as $key) {
            $entry = $this->get($key);

            if ($entry !== null) {
                $entries[$key] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param array<string, CacheEntry> $entries
     */
    public function setMany(array $entries): void
    {
        foreach ($entries as $key => $entry) {
            $this->set($key, $entry->value, $entry->expiresAt);
        }
    }

    /**
     * @param list<string> $keys
     */
    public function deleteMany(array $keys): bool
    {
        $unique = [];

        foreach ($keys as $key) {
            $unique[$key] = true;
        }

        foreach (array_keys($unique) as $key) {
            $path = $this->path($key);

            if (!is_file($path)) {
                continue;
            }

            $this->removeCacheFile($path);
        }

        return true;
    }

    public function clear(): bool
    {
        $entries = self::performFilesystemOperation(fn (): array|false => scandir($this->directory));

        if (!is_array($entries)) {
            throw new CacheException(sprintf('Unable to scan cache directory: %s', $this->directory));
        }

        $prefix = $this->namespaceHash . '_';
        $lockPrefix = '.' . $this->namespaceHash . '_lock_';

        foreach ($entries as $entry) {
            if (str_starts_with($entry, $prefix) && str_ends_with($entry, $this->extension)) {
                $path = $this->directory . \DIRECTORY_SEPARATOR . $entry;

                if (!is_file($path)) {
                    continue;
                }

                $this->removeCacheFile($path);

                continue;
            }

            if (str_starts_with($entry, $prefix) && str_contains($entry, '.tmp.')) {
                $path = $this->directory . \DIRECTORY_SEPARATOR . $entry;

                if (is_file($path)) {
                    $this->removeCacheFile($path);
                }

                continue;
            }

            if (str_starts_with($entry, $lockPrefix) && str_ends_with($entry, '.lock')) {
                $path = $this->directory . \DIRECTORY_SEPARATOR . $entry;
                $handle = self::performFilesystemOperation(fn (): mixed => fopen($path, 'r'));

                if (is_resource($handle)) {
                    try {
                        $locked = self::performFilesystemOperation(fn (): bool => flock($handle, \LOCK_EX | \LOCK_NB));

                        if ($locked) {
                            $this->removeCacheFile($path);
                            self::performFilesystemOperation(fn (): bool => flock($handle, \LOCK_UN));
                        }
                    } finally {
                        self::performFilesystemOperation(fn (): bool => fclose($handle));
                    }
                }
            }
        }

        return true;
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    public function withLock(string $key, callable $callback): mixed
    {
        $this->ensureDirectory(false);
        $path = $this->lockPath($key);
        $handle = self::performFilesystemOperation(fn (): mixed => fopen($path, 'c'));

        if (!is_resource($handle)) {
            throw new CacheException(sprintf('Unable to open cache lock file: %s', $path));
        }

        $modeChanged = self::performFilesystemOperation(fn (): bool => chmod($path, self::FILE_MODE));

        if (!$modeChanged) {
            self::performFilesystemOperation(fn (): bool => fclose($handle));

            throw new CacheException(sprintf('Unable to set permissions on cache lock file: %s', $path));
        }

        try {
            if (Coroutine::getCurrent() !== null) {
                while (!self::performFilesystemOperation(fn (): bool => flock($handle, \LOCK_EX | \LOCK_NB))) {
                    delay(0.005);
                }
            } elseif (!self::performFilesystemOperation(fn (): bool => flock($handle, \LOCK_EX))) {
                throw new CacheException(sprintf('Unable to lock cache file: %s', $path));
            }

            return $callback();
        } finally {
            self::performFilesystemOperation(fn (): bool => flock($handle, \LOCK_UN));
            self::performFilesystemOperation(fn (): bool => fclose($handle));
        }
    }

    private function lockPath(string $key): string
    {
        return $this->directory . \DIRECTORY_SEPARATOR . '.'
            . $this->namespaceHash . '_lock_' . hash('sha256', $key) . '.lock';
    }

    private function path(string $key): string
    {
        if (isset($this->paths[$key])) {
            return $this->paths[$key];
        }

        $keyHash = hash('sha256', $key);
        $path = $this->directory . \DIRECTORY_SEPARATOR . $this->namespaceHash . '_' . $keyHash . $this->extension;

        if (count($this->paths) >= self::MAX_CACHED_PATHS) {
            unset($this->paths[array_key_first($this->paths)]);
        }

        return $this->paths[$key] = $path;
    }

    private function ensureDirectory(bool $validateWritable = true): void
    {
        if (!is_dir($this->directory)) {
            $created = self::performFilesystemOperation(fn (): bool => mkdir($this->directory, self::DIRECTORY_MODE, true));

            if (!$created && !is_dir($this->directory)) {
                throw new CacheException(sprintf('Unable to create cache directory: %s', $this->directory));
            }
        }

        if (!$validateWritable) {
            return;
        }

        if (!is_writable($this->directory)) {
            throw new CacheException(sprintf('Cache directory is not writable: %s', $this->directory));
        }

        $permissions = self::performFilesystemOperation(fn (): int|false => fileperms($this->directory));

        if (!is_int($permissions) || ($permissions & 0222) === 0) {
            throw new CacheException(sprintf('Cache directory is not writable: %s', $this->directory));
        }
    }

    private function removeCacheFile(string $path, string $message = 'Unable to delete cache file: %s'): void
    {
        $deleted = self::performFilesystemOperation(fn (): bool => unlink($path));

        if (!$deleted && is_file($path)) {
            throw new CacheException(sprintf($message, $path));
        }
    }

    private static function performFilesystemOperation(callable $operation): mixed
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

    /**
     * @phpstan-assert-if-true array{expiresAt: float|int|null, value: mixed} $data
     */
    private static function isValidPayload(mixed $data): bool
    {
        if (!is_array($data)) {
            return false;
        }

        if (!array_key_exists('expiresAt', $data) || !array_key_exists('value', $data)) {
            return false;
        }

        $expiresAt = $data['expiresAt'];

        return $expiresAt === null || is_float($expiresAt) || is_int($expiresAt);
    }
}
