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

        if ($normalized === '' || $extension === '') {
            throw new CacheException('File cache directory and extension must not be empty');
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
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $contents = @file_get_contents($path);

        if ($contents === false) {
            if (!is_file($path)) {
                return null;
            }

            throw new CacheException(sprintf('Unable to read cache file: %s', $path));
        }

        $decoded = $this->serializer->decode($contents);
        $data = $decoded['value'];

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!$decoded['valid'] || !self::isValidPayload($data)) {
            @unlink($path);

            return null;
        }

        $expiresAt = $data['expiresAt'] === null ? null : (float) $data['expiresAt'];

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if ($expiresAt !== null && $expiresAt <= microtime(true)) {
            @unlink($path);

            return null;
        }

        return new CacheEntry($data['value'], $expiresAt);
    }

    public function set(string $key, mixed $value, ?float $expiresAt): void
    {
        $path = $this->path($key);

        if ($expiresAt !== null && $expiresAt <= microtime(true)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (is_file($path) && !@unlink($path)) {
                throw new CacheException(sprintf('Unable to delete expired cache file: %s', $path));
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
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (@file_put_contents($temporary, $contents) !== strlen($contents)) {
                throw new CacheException(sprintf('Unable to write cache file: %s', $temporary));
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            }

            @chmod($temporary, self::FILE_MODE);

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@rename($temporary, $path)) {
                throw new CacheException(sprintf('Unable to move cache file into place: %s', $path));
            }
        } catch (\Throwable $error) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (is_file($temporary)) {
                @unlink($temporary);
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

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!@unlink($path) && is_file($path)) {
            throw new CacheException(sprintf('Unable to delete cache file: %s', $path));
        }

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
        $success = true;

        foreach ($keys as $key) {
            if (!$this->delete($key)) {
                $success = false;
            }
        }

        return $success;
    }

    public function clear(): bool
    {
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $entries = @scandir($this->directory);

        if ($entries === false) {
            throw new CacheException(sprintf('Unable to scan cache directory: %s', $this->directory));
        }

        $prefix = $this->namespaceHash . '_';

        foreach ($entries as $entry) {
            if (!str_starts_with($entry, $prefix) || !str_ends_with($entry, $this->extension)) {
                continue;
            }

            $path = $this->directory . \DIRECTORY_SEPARATOR . $entry;

            if (!is_file($path)) {
                continue;
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@unlink($path) && is_file($path)) {
                throw new CacheException(sprintf('Unable to delete cache file: %s', $path));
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
        $handle = @fopen($path, 'c');

        if ($handle === false) {
            throw new CacheException(sprintf('Unable to open cache lock file: %s', $path));
        }

        @chmod($path, self::FILE_MODE);

        try {
            if (Coroutine::getCurrent() !== null) {
                while (!@flock($handle, \LOCK_EX | \LOCK_NB)) {
                    delay(0.005);
                }
            } elseif (!@flock($handle, \LOCK_EX)) {
                throw new CacheException(sprintf('Unable to lock cache file: %s', $path));
            }

            return $callback();
        } finally {
            @flock($handle, \LOCK_UN);
            @fclose($handle);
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
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@mkdir($this->directory, self::DIRECTORY_MODE, true) && !is_dir($this->directory)) {
                throw new CacheException(sprintf('Unable to create cache directory: %s', $this->directory));
            }
        }

        if (!$validateWritable) {
            return;
        }

        if (!is_writable($this->directory)) {
            throw new CacheException(sprintf('Cache directory is not writable: %s', $this->directory));
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $permissions = @fileperms($this->directory);

        if ($permissions === false || ($permissions & 0222) === 0) {
            throw new CacheException(sprintf('Cache directory is not writable: %s', $this->directory));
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
