<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Mutex;
use RuntimeException;

final class FileMutex
{
    /** @var array<string, resource> */
    private static array $handles = [];

    /** @var array<string, array{key: string, depth: int}> */
    private static array $owners = [];

    /** @var array<string, Mutex> */
    private static array $mutexes = [];

    public function __construct(
        private readonly string $path,
    ) {
    }

    public static function default(?string $scope = null): self
    {
        $override = \getenv('RENESANS_WEBDAV_LOCK_DIR');

        if (\is_string($override) && \trim($override) !== '' && self::isAbsolutePath(\trim($override))) {
            $directory = \rtrim(\trim($override), '/\\') . \DIRECTORY_SEPARATOR . 'renesans-webdav-locks';
        } else {
            $user = \function_exists('posix_geteuid') ? \posix_geteuid() : \getmyuid();
            $directory = \rtrim(\sys_get_temp_dir(), '/\\')
                . \DIRECTORY_SEPARATOR . 'renesans-webdav-locks-' . $user;
        }

        $name = $scope === null || \trim($scope) === ''
            ? 'default'
            : \substr(\hash('sha256', $scope), 0, 24);

        return new self($directory . \DIRECTORY_SEPARATOR . $name . '.lock');
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(callable $operation): mixed
    {
        $key = $this->contextKey();
        $owner = self::$owners[$this->path] ?? null;

        if ($owner !== null && $owner['key'] === $key) {
            self::$owners[$this->path] = ['key' => $key, 'depth' => $owner['depth'] + 1];

            try {
                return $operation();
            } finally {
                $current = self::$owners[$this->path];
                self::$owners[$this->path] = ['key' => $key, 'depth' => $current['depth'] - 1];
            }
        }

        $coroutine = Coroutine::getCurrent();
        $mutex = self::$mutexes[$this->path] ??= new Mutex();
        $locked = false;

        if ($coroutine !== null) {
            $mutex->lock();
            $locked = true;
        } elseif ($mutex->isLocked()) {
            throw new RuntimeException('Unable to acquire lock coordination outside a coroutine while locked');
        }

        try {
            $handle = $this->handle();

            if (!\flock($handle, \LOCK_EX)) {
                throw new RuntimeException('Unable to acquire lock coordination');
            }

            self::$owners[$this->path] = ['key' => $key, 'depth' => 1];

            try {
                return $operation();
            } finally {
                unset(self::$owners[$this->path]);
                \flock($handle, \LOCK_UN);
            }
        } finally {
            if ($locked) {
                $mutex->unlock();
            }
        }
    }

    /**
     * @return resource
     */
    private function handle()
    {
        $handle = self::$handles[$this->path] ?? null;

        if ($handle !== null && \is_resource($handle)) {
            return $handle;
        }

        $handle = $this->openHandle();
        self::$handles[$this->path] = $handle;

        return $handle;
    }

    /**
     * @return resource
     */
    private function openHandle()
    {
        $directory = \dirname($this->path);

        if (\is_link($directory)) {
            throw new RuntimeException('Lock coordination directory must not be a symbolic link');
        }

        if (!\is_dir($directory) && !self::quietBool(fn (): bool => \mkdir($directory, 0700, true)) && !\is_dir($directory)) {
            throw new RuntimeException('Unable to create lock coordination directory');
        }

        $directoryStat = self::quietMixed(fn (): array|false => \lstat($directory));

        if (
            !\is_array($directoryStat)
            || ($directoryStat['mode'] & 0170000) !== 0040000
        ) {
            throw new RuntimeException('Lock coordination directory is invalid');
        }

        self::quietBool(fn (): bool => \chmod($directory, 0700));

        if (\is_link($this->path)) {
            throw new RuntimeException('Lock coordination file must not be a symbolic link');
        }

        $opened = self::quietMixed(fn (): mixed => \fopen($this->path, 'x+b'));

        if (!\is_resource($opened)) {
            if (self::isSymlink($this->path)) {
                throw new RuntimeException('Lock coordination file must not be a symbolic link');
            }

            $opened = self::quietMixed(fn (): mixed => \fopen($this->path, 'c+b'));
        }

        if (!\is_resource($opened)) {
            throw new RuntimeException('Unable to open lock coordination file');
        }

        self::quietBool(fn (): bool => \chmod($this->path, 0600));

        $stat = \fstat($opened);
        $lstat = self::quietMixed(fn (): array|false => \lstat($this->path));

        if (
            !\is_array($stat)
            || !\is_array($lstat)
            || ($lstat['mode'] & 0170000) === 0120000
            || $stat['dev'] !== $lstat['dev']
            || $stat['ino'] !== $lstat['ino']
        ) {
            \fclose($opened);

            throw new RuntimeException('Lock coordination file identity verification failed');
        }

        return $opened;
    }

    private function contextKey(): string
    {
        $id = Coroutine::getCurrentId();

        return $id === null ? 'process:' . \getmypid() : 'coroutine:' . $id;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return \str_starts_with($path, '/') || \preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;
    }

    private static function isSymlink(string $path): bool
    {
        return \is_link($path);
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
