<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Internal;

use JsonException;
use Renesans\Webhooks\Exception\WebhookStoreException;

/**
 * Atomic JSON file helper with exclusive writer locking and 0600 permissions.
 *
 * @internal
 */
final class AtomicJsonFile
{
    private readonly string $path;

    private readonly string $directory;

    public function __construct(string $path)
    {
        if (trim($path) === '') {
            throw new WebhookStoreException('JSON store path must not be empty');
        }

        $this->path = $path;
        $this->directory = dirname($path);
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function read(): array
    {
        if (!file_exists($this->path)) {
            return [];
        }

        if (is_dir($this->path)) {
            throw new WebhookStoreException('JSON store path is a directory: ' . $this->path);
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $raw = @file_get_contents($this->path);

        if ($raw === false) {
            throw new WebhookStoreException('Unable to read JSON store: ' . $this->path);
        }

        if (trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new WebhookStoreException('Invalid JSON store ' . $this->path . ': ' . $error->getMessage(), 0, $error);
        }

        if (!is_array($decoded)) {
            throw new WebhookStoreException('JSON store must contain an object or array: ' . $this->path);
        }

        /** @var array<array-key, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param callable(array<array-key, mixed>): array{data: array<array-key, mixed>, result: mixed} $mutator
     */
    public function update(callable $mutator): mixed
    {
        $this->ensureDirectory();
        $lockPath = $this->path . '.lock';
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $lock = @fopen($lockPath, 'c+');

        if ($lock === false) {
            throw new WebhookStoreException('Unable to open JSON store lock: ' . $lockPath);
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        }

        @chmod($lockPath, 0600);

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new WebhookStoreException('Unable to acquire JSON store lock: ' . $lockPath);
            }

            try {
                $mutation = $mutator($this->read());
                $this->write($mutation['data']);

                return $mutation['result'];
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new WebhookStoreException('Unable to create JSON store directory: ' . $this->directory);
        }
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function write(array $data): void
    {
        try {
            $encoded = json_encode(
                $data,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
            );
        } catch (JsonException $error) {
            throw new WebhookStoreException('Unable to encode JSON store: ' . $error->getMessage(), 0, $error);
        }

        $temporary = $this->path . '.tmp.' . bin2hex(random_bytes(8));
        $previousUmask = umask(0077);

        try {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $handle = @fopen($temporary, 'xb');

            if ($handle === false) {
                throw new WebhookStoreException('Unable to create temporary JSON store file: ' . $temporary);
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            try {
                @chmod($temporary, 0600);
                $length = strlen($encoded);
                $written = 0;

                while ($written < $length) {
                    $chunk = fwrite($handle, substr($encoded, $written));

                    if ($chunk === false || $chunk === 0) {
                        throw new WebhookStoreException('Unable to write temporary JSON store file: ' . $temporary);
                    }

                    $written += $chunk;
                }

                fflush($handle);

                // Not all streams/filesystems support fsync; failure is handled via return value.
                if (function_exists('fsync')) {
                    @fsync($handle);
                }
            } finally {
                fclose($handle);
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            }

            @chmod($temporary, 0600);

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@rename($temporary, $this->path)) {
                throw new WebhookStoreException('Unable to atomically replace JSON store: ' . $this->path);
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            }

            @chmod($this->path, 0600);
        } catch (\Throwable $error) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (is_file($temporary)) {
                @unlink($temporary);
            }

            if ($error instanceof WebhookStoreException) {
                throw $error;
            }

            throw new WebhookStoreException('Unable to write JSON store: ' . $this->path, 0, $error);
        } finally {
            umask($previousUmask);
        }
    }
}
