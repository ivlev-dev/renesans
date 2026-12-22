<?php

declare(strict_types=1);

namespace Renesans\Features;

use JsonException;
use Psr\Log\LoggerInterface;
use Throwable;

final class JsonFileFeatureStore implements FeatureStoreInterface
{
    /** @var array<string, FeatureFlag>|null */
    private ?array $cachedFlags = null;

    private ?string $cachedSignature = null;

    public function __construct(
        private readonly string $path,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function get(string $name): ?FeatureFlag
    {
        return $this->read()[$name] ?? null;
    }

    public function all(): array
    {
        return $this->read();
    }

    public function set(FeatureFlag $flag): void
    {
        $this->mutate(static function (array $flags) use ($flag): array {
            $flags[$flag->name] = $flag;

            return $flags;
        });
    }

    public function delete(string $name): void
    {
        $this->mutate(static function (array $flags) use ($name): array {
            unset($flags[$name]);

            return $flags;
        });
    }

    /**
     * @param callable(array<string, FeatureFlag>): array<string, FeatureFlag> $callback
     */
    private function mutate(callable $callback): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) || !is_writable($directory)) {
            throw $this->error('Feature store directory is not writable: ' . $directory);
        }

        $lockPath = $this->path . '.lock';
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw $this->error('Unable to open feature store lock file: ' . $lockPath);
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw $this->error('Unable to acquire feature store lock: ' . $lockPath);
            }

            try {
                $flags = $this->read();
                $updated = $callback($flags);
                $this->write($updated);
                $this->remember($updated);
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * @return array<string, FeatureFlag>
     */
    private function read(): array
    {
        clearstatcache(true, $this->path);

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $mtime = @filemtime($this->path);
        if ($mtime === false) {
            $this->cachedFlags = null;
            $this->cachedSignature = null;

            return [];
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $size = @filesize($this->path);
        $signature = $mtime . ':' . ($size === false ? -1 : $size);

        if ($this->cachedFlags !== null && $this->cachedSignature === $signature) {
            return $this->cachedFlags;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $contents = @file_get_contents($this->path);
        if ($contents === false) {
            throw $this->error('Unable to read feature store file: ' . $this->path);
        }

        if (trim($contents) === '') {
            $this->cachedFlags = [];
            $this->cachedSignature = $signature;

            return [];
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw $this->error('Invalid JSON in feature store file: ' . $this->path, $exception);
        }

        if (!is_array($decoded) || !array_key_exists('flags', $decoded) || !is_array($decoded['flags'])) {
            throw $this->error('Feature store file must contain an object with a "flags" object');
        }

        $flags = [];
        foreach ($decoded['flags'] as $key => $data) {
            if (!is_string($key) || !is_array($data)) {
                throw $this->error('Invalid feature flag entry in store file');
            }

            try {
                $flag = FeatureFlag::fromArray($data);
            } catch (InvalidFeatureFlagException $exception) {
                throw $this->error('Invalid feature flag in store file: ' . $key, $exception);
            }

            if ($flag->name !== $key) {
                throw $this->error('Feature flag key mismatch for: ' . $key);
            }
            $flags[$key] = $flag;
        }

        $this->cachedFlags = $flags;
        $this->cachedSignature = $signature;

        return $flags;
    }

    /**
     * @param array<string, FeatureFlag> $flags
     */
    private function remember(array $flags): void
    {
        clearstatcache(true, $this->path);

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $mtime = @filemtime($this->path);
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $size = @filesize($this->path);

        $this->cachedFlags = $flags;
        $this->cachedSignature = $mtime === false
            ? null
            : $mtime . ':' . ($size === false ? -1 : $size);
    }

    /**
     * @param array<string, FeatureFlag> $flags
     */
    private function write(array $flags): void
    {
        $encodedFlags = [];
        foreach ($flags as $name => $flag) {
            $encodedFlags[$name] = $flag->toArray();
        }

        try {
            $json = json_encode(
                ['flags' => $encodedFlags],
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $exception) {
            throw $this->error('Unable to encode feature store', $exception);
        }

        $directory = dirname($this->path);
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $tempPath = @tempnam($directory, '.features-');
        if ($tempPath === false) {
            throw $this->error('Unable to create temporary feature store file');
        }

        try {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (@file_put_contents($tempPath, $json . "\n") === false) {
                throw $this->error('Unable to write temporary feature store file');
            }
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@rename($tempPath, $this->path)) {
                throw $this->error('Unable to replace feature store file: ' . $this->path);
            }
        } finally {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private function error(string $message, ?Throwable $previous = null): FeatureStoreException
    {
        $exception = new FeatureStoreException($message, 0, $previous);
        $this->logger?->error($message, ['exception' => $exception]);

        return $exception;
    }
}
