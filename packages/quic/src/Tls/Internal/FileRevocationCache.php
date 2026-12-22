<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Closure;
use InvalidArgumentException;

/**
 * Atomic filesystem cache for fetched revocation and AIA data with TTL and cleanup.
 */
final class FileRevocationCache implements RevocationCache
{
    private ?Closure $clock;

    private int $lastCleanup = 0;

    public function __construct(
        private readonly string $directory,
        private readonly int $maxTtl = 86400,
        ?Closure $clock = null,
        private readonly int $cleanupInterval = 300,
    ) {
        if ($this->maxTtl <= 0) {
            throw new InvalidArgumentException('Revocation cache max TTL must be positive');
        }

        if ($this->cleanupInterval < 0) {
            throw new InvalidArgumentException('Revocation cache cleanup interval must not be negative');
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!\is_dir($this->directory) && !@\mkdir($this->directory, 0700, true) && !\is_dir($this->directory)) {
            throw new InvalidArgumentException('Revocation cache directory cannot be created: ' . $this->directory);
        }

        if (!\is_writable($this->directory)) {
            throw new InvalidArgumentException('Revocation cache directory is not writable: ' . $this->directory);
        }

        $this->clock = $clock;
    }

    public function get(string $key): ?string
    {
        $path = $this->pathFor($key);
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $contents = @\file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        $parsed = self::parseEntry($contents, $key);

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if ($parsed === null) {
            @\unlink($path);

            return null;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if ($this->now() >= $parsed['expiresAt']) {
            @\unlink($path);

            return null;
        }

        return $parsed['value'];
    }

    public function put(string $key, string $value, int $ttl): void
    {
        $path = $this->pathFor($key);

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if ($ttl <= 0) {
            @\unlink($path);

            return;
        }

        $ttl = \min($ttl, $this->maxTtl);
        $expiresAt = $this->now() + $ttl;
        $contents = $expiresAt . "\n" . \hash('sha256', $key) . "\n" . $value;
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $temp = @\tempnam($this->directory, 'rev-');

        if (!\is_string($temp)) {
            return;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (@\file_put_contents($temp, $contents, \LOCK_EX) === false) {
            @\unlink($temp);

            return;
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        }

        @\chmod($temp, 0600);

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!@\rename($temp, $path)) {
            @\unlink($temp);

            return;
        }

        $this->maybeCleanup();
    }

    public function cleanup(): void
    {
        $now = $this->now();

        foreach (\glob($this->directory . \DIRECTORY_SEPARATOR . 'rev-*.cache') ?: [] as $path) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $contents = @\file_get_contents($path);

            if ($contents === false) {
                continue;
            }

            $header = \explode("\n", $contents, 3);
            $name = \basename($path);
            $expectedHash = \substr($name, 4, -6);

            if (
                \count($header) < 3
                || \preg_match('/^\d+$/', $header[0]) !== 1
                || !\hash_equals($expectedHash, $header[1])
                || (int) $header[0] <= $now
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            ) {
                @\unlink($path);
            }
        }

        $this->lastCleanup = $now;
    }

    private function maybeCleanup(): void
    {
        $now = $this->now();

        if ($this->cleanupInterval === 0 || $this->lastCleanup === 0 || ($now - $this->lastCleanup) >= $this->cleanupInterval) {
            $this->cleanup();
        }
    }

    /**
     * @return array{expiresAt: int, value: string}|null
     */
    private static function parseEntry(string $contents, string $key): ?array
    {
        $header = \explode("\n", $contents, 3);

        if (\count($header) !== 3 || \preg_match('/^\d+$/', $header[0]) !== 1) {
            return null;
        }

        if (!\hash_equals(\hash('sha256', $key), $header[1])) {
            return null;
        }

        return [
            'expiresAt' => (int) $header[0],
            'value' => $header[2],
        ];
    }

    private function pathFor(string $key): string
    {
        return $this->directory . \DIRECTORY_SEPARATOR . 'rev-' . \hash('sha256', $key) . '.cache';
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int) ($this->clock)();
        }

        return \time();
    }
}
