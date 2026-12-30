<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Internal;

use Renesans\Webhooks\Exception\WebhookStoreException;

final class JournalFile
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

    public function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (!self::quietBool(fn (): bool => mkdir($this->directory, 0700, true)) && !is_dir($this->directory)) {
            throw new WebhookStoreException('Unable to create JSON store directory: ' . $this->directory);
        }
    }

    public function withExclusive(callable $operation): mixed
    {
        return $this->withLock(LOCK_EX, $operation);
    }

    public function withShared(callable $operation): mixed
    {
        return $this->withLock(LOCK_SH, $operation);
    }

    private function withLock(int $mode, callable $operation): mixed
    {
        $this->ensureDirectory();
        $lockPath = $this->path . '.lock';

        if (is_link($lockPath)) {
            throw new WebhookStoreException('JSON store lock must not be a symbolic link: ' . $lockPath);
        }

        $lock = self::quietMixed(fn (): mixed => fopen($lockPath, 'c+'));

        if (!is_resource($lock)) {
            throw new WebhookStoreException('Unable to open JSON store lock: ' . $lockPath);
        }

        self::quietBool(fn (): bool => chmod($lockPath, 0600));

        try {
            if (!flock($lock, $mode === LOCK_EX ? LOCK_EX : LOCK_SH)) {
                throw new WebhookStoreException('Unable to acquire JSON store lock: ' . $lockPath);
            }

            try {
                return $operation();
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }

    public function size(): ?int
    {
        if (!file_exists($this->path) && !is_link($this->path)) {
            return null;
        }

        if (is_link($this->path)) {
            throw new WebhookStoreException('JSON store must not be a symbolic link: ' . $this->path);
        }

        if (is_dir($this->path)) {
            throw new WebhookStoreException('JSON store path is a directory: ' . $this->path);
        }

        \clearstatcache(true, $this->path);
        $stat = self::quietMixed(fn (): array|false => stat($this->path));

        return is_array($stat) ? $stat['size'] : null;
    }

    public function signature(): ?string
    {
        \clearstatcache(true, $this->path);
        $stat = self::quietMixed(fn (): array|false => stat($this->path));

        if (!is_array($stat)) {
            return null;
        }

        return $stat['dev'] . ':' . $stat['ino'] . ':' . $stat['size'] . ':' . $stat['mtime'] . ':' . $stat['ctime'];
    }

    public function identity(): ?string
    {
        \clearstatcache(true, $this->path);
        $stat = self::quietMixed(fn (): array|false => stat($this->path));

        if (!is_array($stat)) {
            return null;
        }

        return $stat['dev'] . ':' . $stat['ino'];
    }

    public function readRaw(): string
    {
        if (!file_exists($this->path)) {
            return '';
        }

        if (is_link($this->path)) {
            throw new WebhookStoreException('JSON store must not be a symbolic link: ' . $this->path);
        }

        if (is_dir($this->path)) {
            throw new WebhookStoreException('JSON store path is a directory: ' . $this->path);
        }

        $raw = self::quietMixed(fn (): mixed => file_get_contents($this->path));

        if (!is_string($raw)) {
            throw new WebhookStoreException('Unable to read JSON store: ' . $this->path);
        }

        return $raw;
    }

    public function readFrom(int $offset): string
    {
        if (!file_exists($this->path)) {
            return '';
        }

        $handle = self::quietMixed(fn (): mixed => fopen($this->path, 'rb'));

        if (!is_resource($handle)) {
            throw new WebhookStoreException('Unable to read JSON store: ' . $this->path);
        }

        try {
            if ($offset > 0 && fseek($handle, $offset) !== 0) {
                throw new WebhookStoreException('Unable to seek JSON store: ' . $this->path);
            }

            $raw = stream_get_contents($handle);

            if ($raw === false) {
                throw new WebhookStoreException('Unable to read JSON store: ' . $this->path);
            }

            return $raw;
        } finally {
            fclose($handle);
        }
    }

    public function appendLine(string $line): void
    {
        if (is_dir($this->path)) {
            throw new WebhookStoreException('JSON store path is a directory: ' . $this->path);
        }

        if (is_link($this->path)) {
            throw new WebhookStoreException('JSON store must not be a symbolic link: ' . $this->path);
        }

        $this->ensureDirectory();
        $payload = $line . "\n";
        $previousUmask = umask(0077);

        try {
            $handle = self::quietMixed(fn (): mixed => fopen($this->path, 'ab'));

            if (!is_resource($handle)) {
                throw new WebhookStoreException('Unable to open JSON store for append: ' . $this->path);
            }

            try {
                self::quietBool(fn (): bool => chmod($this->path, 0600));
                $length = strlen($payload);
                $offset = 0;

                while ($offset < $length) {
                    $written = fwrite($handle, substr($payload, $offset));

                    if ($written === false || $written === 0) {
                        throw new WebhookStoreException('Unable to append JSON store: ' . $this->path);
                    }

                    $offset += $written;
                }

                fflush($handle);

                if (function_exists('fsync')) {
                    self::quietBool(fn (): bool => fsync($handle));
                }
            } finally {
                fclose($handle);
            }

            self::quietBool(fn (): bool => chmod($this->path, 0600));
        } finally {
            umask($previousUmask);
        }
    }

    /**
     * @param list<string> $lines
     */
    public function replaceLines(array $lines): void
    {
        $this->ensureDirectory();
        $encoded = $lines === [] ? '' : implode("\n", $lines) . "\n";
        $temporary = $this->path . '.tmp.' . bin2hex(random_bytes(8));
        $previousUmask = umask(0077);

        try {
            $handle = self::quietMixed(fn (): mixed => fopen($temporary, 'xb'));

            if (!is_resource($handle)) {
                throw new WebhookStoreException('Unable to create temporary JSON store file: ' . $temporary);
            }

            try {
                self::quietBool(fn (): bool => chmod($temporary, 0600));
                $length = strlen($encoded);
                $offset = 0;

                while ($offset < $length) {
                    $written = fwrite(
                        $handle,
                        substr($encoded, $offset, max(1, min(1048576, $length - $offset))),
                    );

                    if ($written === false || $written === 0) {
                        throw new WebhookStoreException('Unable to write temporary JSON store file: ' . $temporary);
                    }

                    $offset += $written;
                }

                fflush($handle);

                if (function_exists('fsync')) {
                    self::quietBool(fn (): bool => fsync($handle));
                }
            } finally {
                fclose($handle);
            }

            self::quietBool(fn (): bool => chmod($temporary, 0600));

            if (!self::quietBool(fn (): bool => rename($temporary, $this->path))) {
                throw new WebhookStoreException('Unable to atomically replace JSON store: ' . $this->path);
            }

            self::quietBool(fn (): bool => chmod($this->path, 0600));
        } catch (\Throwable $error) {
            if (is_file($temporary)) {
                self::quietBool(fn (): bool => unlink($temporary));
            }

            if ($error instanceof WebhookStoreException) {
                throw $error;
            }

            throw new WebhookStoreException('Unable to write JSON store: ' . $this->path, 0, $error);
        } finally {
            umask($previousUmask);
        }
    }

    public function truncate(int $size): void
    {
        $handle = self::quietMixed(fn (): mixed => fopen($this->path, 'c+b'));

        if (!is_resource($handle)) {
            throw new WebhookStoreException('Unable to open JSON store for repair: ' . $this->path);
        }

        try {
            if (!ftruncate($handle, max(0, $size))) {
                throw new WebhookStoreException('Unable to repair JSON store: ' . $this->path);
            }

            fflush($handle);

            if (function_exists('fsync')) {
                self::quietBool(fn (): bool => fsync($handle));
            }
        } finally {
            fclose($handle);
        }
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
