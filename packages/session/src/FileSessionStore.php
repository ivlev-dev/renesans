<?php

declare(strict_types=1);

namespace Renesans\Session;

use InvalidArgumentException;

final class FileSessionStore implements SessionStoreInterface, SessionStoreTouchInterface, SessionStoreClockInterface, SessionStoreLockInterface, SessionStoreUserInterface
{
    private const string ID_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

    private const string FILE_SUFFIX = '.session';

    private readonly string $directory;

    /**
     * @var array<string, array{token: string, handle: resource}>
     */
    private array $locks = [];

    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    public function __construct(string $directory, ?\Closure $clock = null)
    {
        $normalized = rtrim($directory, '/\\');

        if ($normalized === '') {
            throw new InvalidArgumentException('Session directory must not be empty');
        }

        $this->directory = $normalized;
        $this->clock = $clock ?? static fn (): int => time();
        $this->ensureDirectory();
    }

    public function acquireLock(string $id, string $token, int $ttlSeconds): bool
    {
        self::assertValidId($id);

        if ($token === '') {
            throw new InvalidArgumentException('Session lock token must not be empty');
        }

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Session lock TTL must be positive');
        }

        $this->ensureDirectory();
        $path = $this->lockPathForId($id);
        $key = $id . "\0" . $token;
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @fopen($path, 'c');

        if ($handle === false) {
            throw new SessionStoreException(sprintf('Unable to open session lock file: %s', $path));
        }

        if (!self::quietBool(fn (): bool => flock($handle, \LOCK_EX | \LOCK_NB))) {
            fclose($handle);

            return false;
        }

        $this->locks[$key] = ['token' => $token, 'handle' => $handle];

        return true;
    }

    public function releaseLock(string $id, string $token): void
    {
        if (!self::isValidId($id)) {
            return;
        }

        $key = $id . "\0" . $token;
        $lock = $this->locks[$key] ?? null;

        if ($lock === null) {
            return;
        }

        unset($this->locks[$key]);
        $handle = $lock['handle'];

        if (is_resource($handle)) {
            self::quietBool(fn (): bool => flock($handle, \LOCK_UN));
            self::quietBool(fn (): bool => fclose($handle));
        }
    }

    public function read(string $id): ?array
    {
        if (!self::isValidId($id)) {
            return null;
        }

        $path = $this->pathForId($id);

        if (!is_file($path)) {
            return null;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new SessionStoreException(sprintf('Unable to read session file: %s', $path));
        }

        $envelope = SessionCodec::decodeEnvelope($contents);

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if ($envelope === null) {
            @unlink($path);

            return null;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if ($envelope['expiresAt'] <= $this->now()) {
            @unlink($path);

            return null;
        }

        return $envelope['data'];
    }

    public function write(string $id, array $data, int $ttlSeconds): void
    {
        self::assertValidId($id);

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Session TTL must be positive');
        }

        $this->writeWithTime($id, $data, $ttlSeconds, $this->now());
    }

    public function writeAt(string $id, array $data, int $ttlSeconds, int $now): void
    {
        self::assertValidId($id);

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Session TTL must be positive');
        }

        $this->writeWithTime($id, $data, $ttlSeconds, $now);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeWithTime(string $id, array $data, int $ttlSeconds, int $now): void
    {
        $this->ensureDirectory();
        $path = $this->pathForId($id);
        $expiresAt = $now + $ttlSeconds;

        try {
            $contents = SessionCodec::encodeEnvelope($data, $expiresAt);
        } catch (InvalidArgumentException $error) {
            throw new SessionStoreException('Unable to encode session data', 0, $error);
        }

        $temporary = $this->directory . \DIRECTORY_SEPARATOR . '.tmp-' . bin2hex(random_bytes(8));
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @fopen($temporary, 'xb');

        if ($handle === false) {
            throw new SessionStoreException(sprintf('Unable to create temporary session file: %s', $temporary));
        }

        $closed = false;

        try {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@chmod($temporary, 0600)) {
                throw new SessionStoreException(sprintf('Unable to set permissions on session file: %s', $temporary));
            }

            $length = strlen($contents);
            $written = 0;

            while ($written < $length) {
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
                $chunk = @fwrite($handle, $written === 0 ? $contents : substr($contents, $written));

                if ($chunk === false || $chunk === 0) {
                    throw new SessionStoreException(sprintf('Unable to write session file: %s', $path));
                }

                $written += $chunk;
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if (!@fflush($handle)) {
                throw new SessionStoreException(sprintf('Unable to flush session file: %s', $path));
            }

            if (!fclose($handle)) {
                throw new SessionStoreException(sprintf('Unable to close session file: %s', $path));
            }

            $closed = true;

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@rename($temporary, $path)) {
                throw new SessionStoreException(sprintf('Unable to move session file into place: %s', $path));
            }
        } catch (\Throwable $error) {
            if (!$closed && is_resource($handle)) {
                fclose($handle);
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (is_file($temporary)) {
                @unlink($temporary);
            }

            if ($error instanceof SessionStoreException) {
                throw $error;
            }

            throw new SessionStoreException(sprintf('Unable to write session file: %s', $path), 0, $error);
        }
    }

    public function touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool
    {
        return $this->touchWithTime($id, $ttlSeconds, $lastActivityAt, null);
    }

    public function touchAt(string $id, int $ttlSeconds, ?int $lastActivityAt, int $now): bool
    {
        return $this->touchWithTime($id, $ttlSeconds, $lastActivityAt, $now);
    }

    private function touchWithTime(string $id, int $ttlSeconds, ?int $lastActivityAt, ?int $now): bool
    {
        self::assertValidId($id);

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Session TTL must be positive');
        }

        $path = $this->pathForId($id);

        if (!is_file($path)) {
            return false;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @fopen($path, 'r+b');

        if ($handle === false) {
            throw new SessionStoreException(sprintf('Unable to open session file for update: %s', $path));
        }

        try {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $header = @fread($handle, SessionCodec::ENVELOPE_HEADER_LENGTH);

            if ($header === false || strlen($header) !== SessionCodec::ENVELOPE_HEADER_LENGTH) {
                fclose($handle);

                return false;
            }

            $now ??= $this->now();
            $newHeader = SessionCodec::updateEnvelopeHeader(
                $header,
                $now + $ttlSeconds,
                $lastActivityAt ?? $now,
            );

            if ($newHeader === null) {
                fclose($handle);

                return false;
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if (@fseek($handle, 0) !== 0) {
                throw new SessionStoreException(sprintf('Unable to seek session file: %s', $path));
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @fwrite($handle, $newHeader);

            if ($written !== strlen($newHeader)) {
                throw new SessionStoreException(sprintf('Unable to update session file: %s', $path));
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if (!@fflush($handle)) {
                throw new SessionStoreException(sprintf('Unable to flush session file: %s', $path));
            }

            if (!fclose($handle)) {
                throw new SessionStoreException(sprintf('Unable to close session file: %s', $path));
            }

            return true;
        } catch (\Throwable $error) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            if ($error instanceof SessionStoreException) {
                throw $error;
            }

            throw new SessionStoreException(sprintf('Unable to touch session file: %s', $path), 0, $error);
        }
    }

    public function destroy(string $id): void
    {
        self::assertValidId($id);
        $path = $this->pathForId($id);

        if (!is_file($path)) {
            return;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!@unlink($path) && is_file($path)) {
            throw new SessionStoreException(sprintf('Unable to delete session file: %s', $path));
        }
    }

    public function destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int
    {
        if ($userId === '' || $sessionKey === '') {
            return 0;
        }

        $entries = self::quietValue(fn (): array|false => scandir($this->directory));

        if ($entries === false) {
            return 0;
        }

        $removed = 0;

        foreach ($entries as $entry) {
            if (!str_ends_with($entry, self::FILE_SUFFIX)) {
                continue;
            }

            $id = substr($entry, 0, -strlen(self::FILE_SUFFIX));

            if (!self::isValidId($id)) {
                continue;
            }

            $payload = $this->read($id);

            if ($payload === null) {
                continue;
            }

            $value = $payload[$sessionKey] ?? null;

            if (is_array($payload['data'] ?? null)) {
                $value = $payload['data'][$sessionKey] ?? $value;
            }

            if ((is_string($value) || is_int($value)) && (string) $value === $userId) {
                $this->destroy($id);
                $removed++;
            }
        }

        return $removed;
    }

    public function gc(int $maxLifetimeSeconds): int
    {
        if ($maxLifetimeSeconds < 0) {
            throw new InvalidArgumentException('Session GC max lifetime must not be negative');
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $entries = @scandir($this->directory);

        if ($entries === false) {
            throw new SessionStoreException(sprintf('Unable to scan session directory: %s', $this->directory));
        }

        $now = $this->now();
        $removed = 0;

        foreach ($entries as $entry) {
            if (!str_ends_with($entry, self::FILE_SUFFIX)) {
                continue;
            }

            $id = substr($entry, 0, -strlen(self::FILE_SUFFIX));

            if (!self::isValidId($id)) {
                continue;
            }

            $path = $this->directory . \DIRECTORY_SEPARATOR . $entry;

            if (!is_file($path)) {
                continue;
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $contents = @file_get_contents($path);

            if ($contents === false) {
                throw new SessionStoreException(sprintf('Unable to read session file: %s', $path));
            }

            $envelope = SessionCodec::decodeEnvelope($contents);
            $remove = false;

            if ($envelope === null || $envelope['expiresAt'] <= $now) {
                $remove = true;
            } else {
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                $mtime = @filemtime($path);

                if ($mtime !== false && $mtime <= $now - $maxLifetimeSeconds) {
                    $remove = true;
                }
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if ($remove && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
                throw new SessionStoreException(sprintf('Unable to create session directory: %s', $this->directory));
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            }

            @chmod($this->directory, 0700);
        }

        if (!is_writable($this->directory)) {
            throw new SessionStoreException(sprintf('Session directory is not writable: %s', $this->directory));
        }
    }

    private function pathForId(string $id): string
    {
        return $this->directory . \DIRECTORY_SEPARATOR . $id . self::FILE_SUFFIX;
    }

    private function lockPathForId(string $id): string
    {
        return $this->directory . \DIRECTORY_SEPARATOR . '.lock-' . $id;
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private static function isValidId(string $id): bool
    {
        $length = strlen($id);

        return $length >= 1 && $length <= 128 && strspn($id, self::ID_CHARS) === $length;
    }

    private static function assertValidId(string $id): void
    {
        if (!self::isValidId($id)) {
            throw new InvalidSessionException('Invalid session ID');
        }
    }

    private static function quietBool(callable $operation): bool
    {
        return (bool) self::quietValue($operation);
    }

    private static function quietValue(callable $operation): mixed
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
