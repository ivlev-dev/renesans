<?php

declare(strict_types=1);

namespace Renesans\DevServer;

use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class InotifyWatcher implements FileWatcherInterface
{
    private const WATCH_MASK = IN_MODIFY
        | IN_CLOSE_WRITE
        | IN_CREATE
        | IN_MOVED_TO
        | IN_MOVED_FROM
        | IN_DELETE
        | IN_ATTRIB
        | IN_DELETE_SELF
        | IN_MOVE_SELF
        | IN_Q_OVERFLOW;

    /**
     * @var resource|null
     */
    private mixed $fd = null;

    /**
     * @var list<string>
     */
    private array $roots = [];

    /**
     * @var array<string, true>
     */
    private array $fileRoots = [];

    /**
     * @var array<string, true>
     */
    private array $directoryRoots = [];

    /**
     * @var array<int, array{path: string, prefix: string, isDir: bool, aux: bool}>
     */
    private array $watches = [];

    /**
     * @var array<string, int>
     */
    private array $watchIds = [];

    private readonly PathFilter $filter;

    private bool $closed = false;

    /**
     * @param list<string> $paths
     * @param list<string> $ignorePatterns
     * @param list<string> $extensions
     */
    public function __construct(
        array $paths,
        array $ignorePatterns = [],
        array $extensions = [],
        private readonly int $debounceMs = 150,
    ) {
        if ($paths === []) {
            throw new InvalidArgumentException('At least one watch path is required');
        }

        if ($debounceMs < 0) {
            throw new InvalidArgumentException('debounceMs must be greater than or equal to 0');
        }

        foreach ($ignorePatterns as $pattern) {
            if (!self::isString($pattern) || trim($pattern) === '') {
                throw new InvalidArgumentException('Ignore patterns must be non-empty strings');
            }

            if ($pattern[0] === '/' && strrpos($pattern, '/') !== false && strrpos($pattern, '/') > 0) {
                // Invalid caller-supplied pattern is expected; failure is reported via false.
                if (@preg_match($pattern, '') === false) {
                    throw new InvalidArgumentException(sprintf('Invalid ignore regex pattern "%s"', $pattern));
                }
            }
        }

        foreach ($extensions as $extension) {
            if (!self::isString($extension) || trim(ltrim($extension, '.')) === '') {
                throw new InvalidArgumentException('Extensions must be non-empty strings');
            }
        }

        $resolvedRoots = [];

        foreach ($paths as $path) {
            if (!self::isString($path) || trim($path) === '') {
                throw new InvalidArgumentException('Watch paths must be non-empty strings');
            }

            $real = realpath($path);

            if ($real === false) {
                throw new InvalidArgumentException(sprintf('Watch path does not exist: %s', $path));
            }

            if (!is_dir($real) && !is_file($real)) {
                throw new InvalidArgumentException(sprintf('Watch path is not a file or directory: %s', $path));
            }

            if (!in_array($real, $resolvedRoots, true)) {
                $resolvedRoots[] = $real;
            }
        }

        usort($resolvedRoots, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->roots = $resolvedRoots;
        $this->filter = new PathFilter($resolvedRoots, $ignorePatterns, $extensions);

        // inotify watch may race with file removal; failure is handled by caller.
        $fd = @inotify_init();

        if (!is_resource($fd)) {
            throw new RuntimeException('Failed to initialize inotify');
        }

        stream_set_blocking($fd, false);
        $this->fd = $fd;

        try {
            $visited = [];

            foreach ($this->roots as $root) {
                if (is_file($root)) {
                    $this->fileRoots[$root] = true;
                    $this->addFileWatch($root, true);
                    $this->ensureParentWatch($root);
                    continue;
                }

                $this->directoryRoots[$root] = true;
                $this->addDirectoryTree($root, true, $visited);
                $this->ensureParentWatch($root);
            }
        } catch (\Throwable $error) {
            $this->close();

            throw $error;
        }
    }

    public function nextBatch(float $timeoutSeconds): ?FileChangeBatch
    {
        $this->ensureOpen();

        $timeoutSeconds = max(0.0, $timeoutSeconds);
        $deadline = $this->now() + $timeoutSeconds;
        $debounceSeconds = $this->debounceMs / 1000.0;
        $collector = null;
        $lastChangeAt = 0.0;

        while (true) {
            $now = $this->now();

            if ($collector !== null && !$collector->isEmpty()) {
                $quietAt = $lastChangeAt + $debounceSeconds;

                if ($now >= $quietAt) {
                    return $collector->toBatch();
                }

                $waitSeconds = $quietAt - $now;
            } else {
                $remaining = $deadline - $now;

                if ($remaining <= 0.0) {
                    return null;
                }

                $waitSeconds = $remaining;
            }

            $ready = $this->select($waitSeconds);

            if ($ready > 0) {
                $collector ??= new ChangeCollector();

                if ($this->readInto($collector)) {
                    $lastChangeAt = $this->now();
                }

                continue;
            }

            if ($ready < 0) {
                continue;
            }

            if ($this->now() >= $deadline && ($collector === null || $collector->isEmpty())) {
                return null;
            }
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        if (is_resource($this->fd)) {
            fclose($this->fd);
        }

        $this->fd = null;
        $this->watches = [];
        $this->watchIds = [];
    }

    public function __destruct()
    {
        $this->close();
    }

    private function ensureOpen(): void
    {
        if ($this->closed || !is_resource($this->fd)) {
            throw new LogicException('InotifyWatcher is closed');
        }
    }

    /**
     * @return resource
     */
    private function requireFd(): mixed
    {
        $this->ensureOpen();

        if (!is_resource($this->fd)) {
            throw new LogicException('InotifyWatcher is closed');
        }

        return $this->fd;
    }

    private function watchFlags(): int
    {
        $flags = self::WATCH_MASK;

        if (defined('IN_DONT_FOLLOW')) {
            $flags |= IN_DONT_FOLLOW;
        }

        return $flags;
    }

    private function ensureParentWatch(string $path): void
    {
        $parent = dirname($path);

        if ($parent === $path || $parent === dirname($parent) || isset($this->watchIds[$parent])) {
            return;
        }

        $fd = $this->requireFd();
        // inotify watch may race with file removal; failure is handled by caller.
        $wd = @inotify_add_watch($fd, $parent, $this->watchFlags());

        if ($wd === false) {
            return;
        }

        $prefix = str_ends_with($parent, '/') ? $parent : $parent . '/';
        $this->watches[$wd] = ['path' => $parent, 'prefix' => $prefix, 'isDir' => true, 'aux' => true];
        $this->watchIds[$parent] = $wd;
    }

    /**
     * @param array<string, true> $visited
     */
    private function addDirectoryTree(string $dir, bool $root, array &$visited): void
    {
        if (!$root && is_link($dir)) {
            return;
        }

        if ($root) {
            $real = $dir;
        } else {
            $real = realpath($dir);

            if ($real === false || !is_dir($real)) {
                return;
            }
        }

        if (isset($visited[$real])) {
            return;
        }

        if (!$root && $this->filter->isIgnored($dir)) {
            return;
        }

        $visited[$real] = true;

        $prefix = str_ends_with($dir, '/') ? $dir : $dir . '/';

        if (isset($this->watchIds[$dir])) {
            $existingWd = $this->watchIds[$dir];

            if (isset($this->watches[$existingWd])) {
                $this->watches[$existingWd]['aux'] = false;
            }
        } else {
            $fd = $this->requireFd();
            // inotify watch may race with file removal; failure is handled by caller.
            $wd = @inotify_add_watch($fd, $dir, $this->watchFlags());

            if ($wd === false) {
                if ($root) {
                    throw new RuntimeException(sprintf('Failed to add inotify watch for: %s', $dir));
                }

                return;
            }

            $this->watches[$wd] = ['path' => $dir, 'prefix' => $prefix, 'isDir' => true, 'aux' => false];
            $this->watchIds[$dir] = $wd;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $entries = @scandir($dir);

        if ($entries === false) {
            return;
        }

        sort($entries, \SORT_STRING);

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $prefix . $entry;

            if (is_link($child)) {
                continue;
            }

            if (is_dir($child)) {
                $this->addDirectoryTree($child, false, $visited);
            }
        }
    }

    private function addFileWatch(string $path, bool $root, bool $bestEffort = false): bool
    {
        if (isset($this->watchIds[$path])) {
            return true;
        }

        if (!$root && $this->filter->isIgnored($path)) {
            return false;
        }

        if (!is_file($path)) {
            if ($root && !$bestEffort) {
                throw new RuntimeException(sprintf('Failed to add inotify watch for: %s', $path));
            }

            return false;
        }

        $fd = $this->requireFd();
        // inotify watch may race with file removal; failure is handled by caller.
        $wd = @inotify_add_watch($fd, $path, $this->watchFlags());

        if ($wd === false) {
            if ($root && !$bestEffort) {
                throw new RuntimeException(sprintf('Failed to add inotify watch for: %s', $path));
            }

            return false;
        }

        $this->watches[$wd] = ['path' => $path, 'prefix' => '', 'isDir' => false, 'aux' => false];
        $this->watchIds[$path] = $wd;

        return true;
    }

    private function removeWatchForPath(string $path): void
    {
        $wd = $this->watchIds[$path] ?? null;

        if ($wd === null) {
            return;
        }

        $fd = $this->fd;

        if (is_resource($fd)) {
            self::quietBool(fn (): bool => inotify_rm_watch($fd, $wd));
        }

        unset($this->watches[$wd], $this->watchIds[$path]);
    }

    private function refreshFileWatch(string $path): void
    {
        $this->removeWatchForPath($path);
        $this->addFileWatch($path, true, true);
    }

    private function removeWatchesUnder(string $path): void
    {
        $prefix = str_ends_with($path, '/') ? $path : $path . '/';

        foreach ($this->watches as $wd => $entry) {
            if ($entry['path'] === $path || str_starts_with($entry['path'], $prefix)) {
                $fd = $this->fd;

                if (is_resource($fd)) {
                    self::quietBool(fn (): bool => inotify_rm_watch($fd, $wd));
                }

                unset($this->watches[$wd]);

                if (($this->watchIds[$entry['path']] ?? null) === $wd) {
                    unset($this->watchIds[$entry['path']]);
                }
            }
        }
    }

    private function rescanRoots(): void
    {
        $visited = [];

        foreach ($this->roots as $root) {
            if (isset($this->fileRoots[$root])) {
                if (is_file($root) && !isset($this->watchIds[$root])) {
                    $this->addFileWatch($root, true, true);
                }

                if (is_file($root)) {
                    $this->ensureParentWatch($root);
                }

                continue;
            }

            if (isset($this->directoryRoots[$root]) && is_dir($root)) {
                $this->addDirectoryTree($root, true, $visited);
                $this->ensureParentWatch($root);
            }
        }
    }

    private function readInto(ChangeCollector $collector): bool
    {
        $fd = $this->fd;

        if (!is_resource($fd)) {
            return false;
        }

        $emitted = false;
        $overflow = false;

        while (true) {
            // inotify watch may race with file removal; failure is handled by caller.
            $rawEvents = @inotify_read($fd);

            if (!is_array($rawEvents) || $rawEvents === []) {
                break;
            }

            foreach ($rawEvents as $rawEvent) {
                if (($rawEvent['mask'] & IN_Q_OVERFLOW) !== 0) {
                    $overflow = true;
                }

                $change = $this->processEvent($rawEvent['wd'], $rawEvent['mask'], $rawEvent['name']);

                if ($change === null) {
                    continue;
                }

                $collector->merge($change);
                $emitted = true;
            }
        }

        if ($overflow) {
            $this->rescanRoots();
        }

        return $emitted;
    }

    private function processEvent(int $wd, int $mask, string $name): ?FileChange
    {
        if (($mask & IN_Q_OVERFLOW) !== 0) {
            $root = $this->roots[0] ?? null;

            if ($root === null) {
                return null;
            }

            return new FileChange($root, FileChangeType::Modified, is_dir($root));
        }

        if (($mask & IN_IGNORED) !== 0) {
            if (isset($this->watches[$wd])) {
                $entry = $this->watches[$wd];

                if (($this->watchIds[$entry['path']] ?? null) === $wd) {
                    unset($this->watchIds[$entry['path']]);
                }

                unset($this->watches[$wd]);

                if (!$entry['isDir'] && isset($this->fileRoots[$entry['path']]) && is_file($entry['path'])) {
                    $this->addFileWatch($entry['path'], true, true);
                }
            }

            return null;
        }

        $entry = $this->watches[$wd] ?? null;

        if ($entry === null) {
            return null;
        }

        if (!$entry['isDir']) {
            return $this->processFileEvent($entry['path'], $mask);
        }

        $dir = $entry['path'];

        if ($entry['aux']) {
            if ($name === '') {
                if (($mask & (IN_DELETE_SELF | IN_MOVE_SELF)) !== 0) {
                    if (($this->watchIds[$dir] ?? null) === $wd) {
                        unset($this->watchIds[$dir]);
                    }

                    unset($this->watches[$wd]);
                }

                return null;
            }

            $childPath = $entry['prefix'] . $name;

            if (isset($this->directoryRoots[$childPath])) {
                if (($mask & IN_ISDIR) !== 0 && ($mask & (IN_CREATE | IN_MOVED_TO)) !== 0) {
                    $visited = [];
                    $this->addDirectoryTree($childPath, true, $visited);

                    return new FileChange($childPath, FileChangeType::Added, true);
                }

                if (($mask & IN_ISDIR) !== 0 && ($mask & (IN_DELETE | IN_MOVED_FROM)) !== 0) {
                    $this->removeWatchesUnder($childPath);

                    return new FileChange($childPath, FileChangeType::Deleted, true);
                }
            }

            if (isset($this->fileRoots[$childPath])) {
                if (($mask & (IN_CREATE | IN_MOVED_TO)) !== 0) {
                    $this->refreshFileWatch($childPath);

                    return new FileChange($childPath, FileChangeType::Added, false);
                }

                if (($mask & (IN_DELETE | IN_MOVED_FROM)) !== 0) {
                    $this->removeWatchForPath($childPath);

                    return new FileChange($childPath, FileChangeType::Deleted, false);
                }
            }

            return null;
        }

        if ($name === '') {
            if (($mask & (IN_DELETE_SELF | IN_MOVE_SELF)) === 0) {
                return null;
            }

            if (($this->watchIds[$dir] ?? null) === $wd) {
                unset($this->watchIds[$dir]);
            }

            unset($this->watches[$wd]);

            if ($this->filter->isIgnored($dir)) {
                return null;
            }

            return new FileChange($dir, FileChangeType::Deleted, true);
        }

        $childPath = $entry['prefix'] . $name;

        if (isset($this->directoryRoots[$childPath]) && ($mask & IN_ISDIR) !== 0) {
            if (($mask & (IN_CREATE | IN_MOVED_TO)) !== 0) {
                $visited = [];
                $this->addDirectoryTree($childPath, true, $visited);

                return new FileChange($childPath, FileChangeType::Added, true);
            }

            if (($mask & (IN_DELETE | IN_MOVED_FROM)) !== 0) {
                $this->removeWatchesUnder($childPath);

                return new FileChange($childPath, FileChangeType::Deleted, true);
            }
        }

        if (isset($this->fileRoots[$childPath])) {
            if (($mask & (IN_CREATE | IN_MOVED_TO)) !== 0) {
                $this->refreshFileWatch($childPath);
            } elseif (($mask & (IN_DELETE | IN_MOVED_FROM)) !== 0) {
                $this->removeWatchForPath($childPath);
            }
        }

        if (($mask & IN_ISDIR) !== 0) {
            if (($mask & (IN_CREATE | IN_MOVED_TO)) !== 0) {
                if ($this->filter->isIgnored($childPath)) {
                    return null;
                }

                $visited = [];
                $this->addDirectoryTree($childPath, false, $visited);

                return new FileChange($childPath, FileChangeType::Added, true);
            }

            if (($mask & (IN_DELETE | IN_MOVED_FROM)) !== 0) {
                $this->removeWatchesUnder($childPath);

                if ($this->filter->isIgnored($childPath)) {
                    return null;
                }

                return new FileChange($childPath, FileChangeType::Deleted, true);
            }

            return null;
        }

        if ($this->filter->isIgnored($childPath) || !$this->filter->extensionAllowed($childPath)) {
            return null;
        }

        if (($mask & (IN_CREATE | IN_MOVED_TO)) !== 0) {
            return new FileChange($childPath, FileChangeType::Added);
        }

        if (($mask & (IN_DELETE | IN_MOVED_FROM)) !== 0) {
            return new FileChange($childPath, FileChangeType::Deleted);
        }

        if (($mask & (IN_MODIFY | IN_CLOSE_WRITE | IN_ATTRIB)) !== 0) {
            return new FileChange($childPath, FileChangeType::Modified);
        }

        return null;
    }

    private function processFileEvent(string $path, int $mask): ?FileChange
    {
        if (($mask & (IN_MOVE_SELF | IN_DELETE_SELF)) !== 0) {
            $wd = $this->watchIds[$path] ?? null;

            if ($wd !== null) {
                $fd = $this->fd;

                if (is_resource($fd)) {
                    self::quietBool(fn (): bool => inotify_rm_watch($fd, $wd));
                }

                unset($this->watches[$wd], $this->watchIds[$path]);
            }

            if (isset($this->fileRoots[$path]) && is_file($path)) {
                $this->addFileWatch($path, true, true);
            }
        }

        if ($this->filter->isIgnored($path) || !$this->filter->extensionAllowed($path)) {
            return null;
        }

        if (($mask & (IN_DELETE_SELF | IN_MOVE_SELF)) !== 0) {
            return new FileChange($path, FileChangeType::Deleted);
        }

        if (($mask & (IN_MODIFY | IN_CLOSE_WRITE | IN_ATTRIB | IN_CREATE)) !== 0) {
            return new FileChange($path, FileChangeType::Modified);
        }

        return null;
    }

    private function select(float $waitSeconds): int
    {
        if (!is_resource($this->fd)) {
            return 0;
        }

        $waitSeconds = max(0.0, $waitSeconds);
        $seconds = (int) floor($waitSeconds);
        $microseconds = (int) (($waitSeconds - $seconds) * 1_000_000);

        if ($microseconds >= 1_000_000) {
            $seconds++;
            $microseconds = 0;
        }

        $read = [$this->fd];
        $write = null;
        $except = null;
        error_clear_last();
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $result = @stream_select($read, $write, $except, $seconds, $microseconds);

        if ($result === false) {
            $error = error_get_last();
            $message = is_array($error) ? $error['message'] : '';

            if (stripos($message, 'interrupted system call') !== false) {
                return -1;
            }

            throw new RuntimeException('Failed to poll inotify descriptor: ' . $message);
        }

        return $result;
    }

    private function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    private static function isString(mixed $value): bool
    {
        return is_string($value);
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
}
