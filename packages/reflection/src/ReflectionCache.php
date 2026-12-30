<?php

declare(strict_types=1);

namespace Renesans\Reflection;

use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;
use Renesans\Reflection\Exception\ClassNotFoundException;
use Renesans\Reflection\Exception\MemberNotFoundException;
use Renesans\Reflection\Internal\MetadataBuilder;
use Throwable;

final class ReflectionCache
{
    private const CACHE_VERSION = 3;
    private const MAX_CACHE_BYTES = 16 * 1024 * 1024;
    private const FILE_PREFIX = 'renesans_reflection_';
    private const FILE_SUFFIX = '.cache';
    private const LEGACY_FILE_SUFFIX = '.php';

    /** @var array<string, ClassMetadata> */
    private array $classes = [];

    /** @var array<string, array<string, MethodMetadata>> */
    private array $methods = [];

    /** @var array<string, array<string, PropertyMetadata>> */
    private array $properties = [];

    /** @var array<string, FunctionMetadata> */
    private array $functions = [];

    private readonly ?string $cacheDir;

    /** @var array<array-key, mixed> */
    private readonly array $allowedClasses;

    /**
     * Creates a metadata cache.
     *
     * When $cacheDir is null only the in-memory cache is used. When a directory is given,
     * class metadata is additionally persisted as serialized data files (never executed as PHP)
     * and reused across instances and processes. The directory is created lazily with 0700
     * permissions and cache files are written with 0600 permissions; cache files owned by another
     * user or writable by group/others are ignored. File-system failures (unwritable directory,
     * failed atomic rename, corrupted cache file) never break metadata resolution: the cache
     * silently degrades to in-memory storage, and corrupted entries are rebuilt from reflection.
     * Writes are atomic (temporary file followed by rename).
     *
     * @param array<array-key, mixed> $allowedClasses classes allowed for serialized object values
     */
    public function __construct(?string $cacheDir = null, array $allowedClasses = [])
    {
        $this->allowedClasses = $allowedClasses;

        if ($cacheDir === null || $cacheDir === '') {
            $this->cacheDir = null;

            return;
        }

        $trimmed = rtrim($cacheDir, '/\\');
        $this->cacheDir = $trimmed === '' ? $cacheDir : $trimmed;
    }

    public function class(string $class): ClassMetadata
    {
        if ($class !== '' && $class[0] === '\\') {
            $normalized = ltrim($class, '\\');
        } else {
            $normalized = $class;
        }

        if ($normalized === '') {
            throw new ClassNotFoundException('Class "" not found');
        }

        $key = strtolower($normalized);
        if (isset($this->classes[$key])) {
            return $this->classes[$key];
        }

        $this->ensureClassExists($normalized);
        $reflection = new ReflectionClass($normalized);
        $path = $this->cacheDir !== null ? $this->cachePath($key) : null;

        if ($path !== null) {
            $cached = $this->loadFromFile($path, $key, $reflection->getFileName());
            if ($cached !== null) {
                $this->rememberClass($key, $cached);

                return $cached;
            }
        }

        $metadata = MetadataBuilder::buildClass($reflection);
        $this->rememberClass($key, $metadata);

        if ($path !== null) {
            $this->saveToFile($path, $key, $metadata);
        }

        return $metadata;
    }

    public function method(string $class, string $method): MethodMetadata
    {
        if ($class !== '' && $class[0] === '\\') {
            $normalizedClass = ltrim($class, '\\');
        } else {
            $normalizedClass = $class;
        }

        if ($normalizedClass === '') {
            throw new ClassNotFoundException('Class "" not found');
        }

        $classKey = strtolower($normalizedClass);
        $methodKey = strtolower($method);
        if (isset($this->methods[$classKey][$methodKey])) {
            return $this->methods[$classKey][$methodKey];
        }

        $this->ensureClassExists($normalizedClass);

        try {
            $reflection = new ReflectionMethod($normalizedClass, $method);
        } catch (ReflectionException $exception) {
            throw new MemberNotFoundException(
                'Method "' . $method . '" not found in class "' . $normalizedClass . '"',
                0,
                $exception,
            );
        }

        $metadata = MetadataBuilder::buildMethod($reflection);
        if ($reflection->isPrivate() && strcasecmp($metadata->declaringClass, $normalizedClass) !== 0) {
            throw new MemberNotFoundException(
                'Method "' . $method . '" not found in class "' . $normalizedClass . '"',
            );
        }
        $this->methods[$classKey][strtolower($metadata->name)] = $metadata;

        return $metadata;
    }

    public function function(string $function): FunctionMetadata
    {
        $normalized = ltrim($function, '\\');
        $key = strtolower($normalized);
        if ($key !== '' && isset($this->functions[$key])) {
            return $this->functions[$key];
        }

        if ($normalized === '' || !function_exists($normalized)) {
            throw new MemberNotFoundException('Function "' . $normalized . '" not found');
        }

        $reflection = new ReflectionFunction($normalized);
        $metadata = MetadataBuilder::buildFunction($reflection);
        $this->functions[strtolower($metadata->name)] = $metadata;

        return $metadata;
    }

    public function property(string $class, string $property): PropertyMetadata
    {
        $normalizedClass = ltrim($class, '\\');
        if ($normalizedClass === '') {
            throw new ClassNotFoundException('Class "" not found');
        }

        $classKey = strtolower($normalizedClass);
        $propertyKey = strtolower($property);
        if (isset($this->properties[$classKey][$propertyKey])) {
            return $this->properties[$classKey][$propertyKey];
        }

        $this->ensureClassExists($normalizedClass);

        try {
            $reflection = new ReflectionProperty($normalizedClass, $property);
        } catch (ReflectionException $exception) {
            throw new MemberNotFoundException(
                'Property "' . $property . '" not found in class "' . $normalizedClass . '"',
                0,
                $exception,
            );
        }

        $metadata = MetadataBuilder::buildProperty($reflection);
        if ($reflection->isPrivate() && strcasecmp($metadata->declaringClass, $normalizedClass) !== 0) {
            throw new MemberNotFoundException(
                'Property "' . $property . '" not found in class "' . $normalizedClass . '"',
            );
        }
        $this->properties[$classKey][strtolower($metadata->name)] = $metadata;

        return $metadata;
    }

    /**
     * @param iterable<string> $classes
     */
    public function warmUp(iterable $classes): void
    {
        foreach ($classes as $class) {
            $metadata = $this->class($class);
            $classKey = strtolower($metadata->name);

            /** @var class-string $className */
            $className = $metadata->name;
            $reflection = new ReflectionClass($className);

            foreach ($reflection->getMethods() as $methodReflection) {
                $method = MetadataBuilder::buildMethod($methodReflection);
                $this->methods[$classKey][strtolower($method->name)] = $method;
            }

            foreach ($reflection->getProperties() as $propertyReflection) {
                $property = MetadataBuilder::buildProperty($propertyReflection);
                $this->properties[$classKey][strtolower($property->name)] = $property;
            }
        }
    }

    public function clear(): void
    {
        $this->classes = [];
        $this->methods = [];
        $this->properties = [];
        $this->functions = [];

        $dir = $this->cacheDir;
        if ($dir === null || !is_dir($dir)) {
            return;
        }

        $files = glob($dir . DIRECTORY_SEPARATOR . self::FILE_PREFIX . '*');
        if ($files === false) {
            return;
        }

        $pattern = '/^' . preg_quote(self::FILE_PREFIX, '/') . '[0-9a-f]{64}(?:\.[0-9a-f]{16})?(?:'
            . preg_quote(self::FILE_SUFFIX, '/') . '|' . preg_quote(self::LEGACY_FILE_SUFFIX, '/') . '|\.tmp)$/';

        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (preg_match($pattern, basename($file)) === 1) {
                @unlink($file);
            }
        }
    }

    public function hasClass(string $class): bool
    {
        $normalized = ltrim($class, '\\');
        if ($normalized === '') {
            return false;
        }

        $key = strtolower($normalized);
        if (isset($this->classes[$key])) {
            return true;
        }

        if ($this->cacheDir === null) {
            return false;
        }

        $path = $this->cachePath($key);

        if (!is_file($path)) {
            return false;
        }

        try {
            $this->ensureClassExists($normalized);
        } catch (ClassNotFoundException) {
            return false;
        }

        $reflection = new ReflectionClass($normalized);
        $metadata = $this->loadFromFile($path, $key, $reflection->getFileName());

        if ($metadata === null) {
            return false;
        }

        $this->rememberClass($key, $metadata);

        return true;
    }

    public function getMemoryCount(): int
    {
        $count = count($this->classes) + count($this->functions);

        foreach ($this->methods as $methods) {
            $count += count($methods);
        }

        foreach ($this->properties as $properties) {
            $count += count($properties);
        }

        return $count;
    }

    public function getCacheDir(): ?string
    {
        return $this->cacheDir;
    }

    /**
     * @phpstan-assert class-string $class
     */
    private function ensureClassExists(string $class): void
    {
        if (
            !class_exists($class)
            && !interface_exists($class)
            && !trait_exists($class)
            && !enum_exists($class)
        ) {
            throw new ClassNotFoundException('Class "' . $class . '" not found');
        }
    }

    private function rememberClass(string $key, ClassMetadata $metadata): void
    {
        $this->classes[$key] = $metadata;

        foreach ($metadata->methods as $name => $method) {
            $this->methods[$key][strtolower($name)] = $method;
        }

        foreach ($metadata->properties as $name => $property) {
            $this->properties[$key][strtolower($name)] = $property;
        }
    }

    private function cachePath(string $key): string
    {
        return $this->cacheDir . DIRECTORY_SEPARATOR . self::FILE_PREFIX . hash('sha256', $key) . self::FILE_SUFFIX;
    }

    private function loadFromFile(string $path, string $key, string|false|null $expectedFileName = null): ?ClassMetadata
    {
        $raw = $this->readTrustedCacheFile($path);

        if ($raw === null) {
            return null;
        }

        // Cached payload may be corrupt or stale; failure is reported via false.
        $payload = @unserialize($raw, ['allowed_classes' => false]);

        if (!is_array($payload) || self::containsObject($payload)) {
            return null;
        }

        if (($payload['version'] ?? null) !== self::CACHE_VERSION) {
            return null;
        }

        if (($payload['key'] ?? null) !== $key) {
            return null;
        }

        $sourceFile = $payload['fileName'] ?? null;
        if ($sourceFile !== false && !is_string($sourceFile)) {
            return null;
        }

        if ($expectedFileName !== null && $sourceFile !== $expectedFileName) {
            return null;
        }

        if (is_string($sourceFile)) {
            if (!is_file($sourceFile)) {
                return null;
            }

            clearstatcache(true, $sourceFile);
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $mtime = @filemtime($sourceFile);
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $size = @filesize($sourceFile);
            if ($mtime === false || $size === false) {
                return null;
            }

            if ($mtime !== ($payload['fileMtime'] ?? null) || $size !== ($payload['fileSize'] ?? null)) {
                return null;
            }

            $storedHash = $payload['fileHash'] ?? null;
            if (!is_string($storedHash) || \strlen($storedHash) !== 64) {
                return null;
            }

            $actualHash = self::quietStringOrFalse(fn (): string|false => hash_file('sha256', $sourceFile));
            if (!is_string($actualHash) || !hash_equals($storedHash, $actualHash)) {
                return null;
            }
        }

        $metadataData = $payload['metadata'] ?? null;
        if (!is_array($metadataData)) {
            return null;
        }

        try {
            return ClassMetadata::fromArray($metadataData, $this->allowedClasses);
        } catch (Throwable) {
            return null;
        }
    }

    private function saveToFile(string $path, string $key, ClassMetadata $metadata): void
    {
        $dir = $this->cacheDir;
        if ($dir === null) {
            return;
        }

        if (!is_dir($dir)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                return;
            }
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        }

        @chmod($dir, 0700);

        if (!$this->isTrustedDirectory($dir)) {
            return;
        }

        $fileMtime = null;
        $fileSize = null;
        $fileHash = null;
        if ($metadata->fileName !== false && is_file($metadata->fileName)) {
            clearstatcache(true, $metadata->fileName);
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $mtime = @filemtime($metadata->fileName);
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $size = @filesize($metadata->fileName);
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $hash = @hash_file('sha256', $metadata->fileName);
            if ($mtime !== false) {
                $fileMtime = $mtime;
            }
            if ($size !== false) {
                $fileSize = $size;
            }
            if (\is_string($hash)) {
                $fileHash = $hash;
            }
        }

        $payload = [
            'version' => self::CACHE_VERSION,
            'key' => $key,
            'fileName' => $metadata->fileName,
            'fileMtime' => $fileMtime,
            'fileSize' => $fileSize,
            'fileHash' => $fileHash,
            'metadata' => $metadata->toArray(),
        ];

        try {
            $code = serialize($payload);
            $token = bin2hex(random_bytes(8));
        } catch (Throwable) {
            return;
        }

        $tempPath = $dir . DIRECTORY_SEPARATOR . self::FILE_PREFIX . hash('sha256', $key) . '.' . $token . '.tmp';
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (@file_put_contents($tempPath, $code, LOCK_EX) === false) {
            @unlink($tempPath);

            return;
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        }

        @chmod($tempPath, 0600);

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!@rename($tempPath, $path)) {
            @unlink($tempPath);
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        } else {
            @chmod($path, 0600);
        }
    }

    private function readTrustedCacheFile(string $path): ?string
    {
        $handle = self::quietMixed(fn (): mixed => fopen($path, 'rb'));

        if ($handle === false) {
            return null;
        }

        try {
            $stat = self::quietMixed(fn (): mixed => fstat($handle));

            if ($stat === false || !$this->isTrustedStat($path, $stat)) {
                return null;
            }

            if ($stat['size'] > self::MAX_CACHE_BYTES) {
                return null;
            }

            $raw = \stream_get_contents($handle, self::MAX_CACHE_BYTES + 1);

            if (!\is_string($raw) || \strlen($raw) > self::MAX_CACHE_BYTES) {
                return null;
            }

            return $raw;
        } finally {
            \fclose($handle);
        }
    }

    /**
     * @param array{uid: int, mode: int, size: int}|array<int|string, mixed> $stat
     */
    private function isTrustedStat(string $path, array $stat): bool
    {
        if (!\function_exists('posix_geteuid')) {
            return false;
        }

        if (($stat['uid'] ?? null) !== \posix_geteuid()) {
            return false;
        }

        if ((((int) ($stat['mode'] ?? 0)) & 0077) !== 0) {
            return false;
        }

        return $this->isTrustedDirectory(\dirname($path));
    }

    private function isTrustedDirectory(string $dir): bool
    {
        if (!\function_exists('posix_geteuid')) {
            return false;
        }

        $stat = self::quietMixed(fn (): mixed => stat($dir));

        if (!\is_array($stat)) {
            return false;
        }

        if (($stat['uid'] ?? null) !== \posix_geteuid()) {
            return false;
        }

        if ((((int) ($stat['mode'] ?? 0)) & 0077) !== 0) {
            return false;
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function containsObject(array $value, int $depth = 0): bool
    {
        if ($depth > 128) {
            return true;
        }

        foreach ($value as $item) {
            if (is_object($item)) {
                return true;
            }

            if (is_array($item) && self::containsObject($item, $depth + 1)) {
                return true;
            }
        }

        return false;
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

    private static function quietStringOrFalse(callable $operation): string|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_string($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
