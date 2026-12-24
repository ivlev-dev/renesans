<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use RuntimeException;

final class FileMutex
{
    /** @var array<string, resource> */
    private static array $handles = [];

    /** @var array<string, int> */
    private static array $depths = [];

    public function __construct(
        private readonly string $path,
    ) {
    }

    public static function default(): self
    {
        return new self(\sys_get_temp_dir() . '/renesans-webdav-locks.lock');
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(callable $operation): mixed
    {
        $depth = self::$depths[$this->path] ?? 0;

        if ($depth > 0) {
            self::$depths[$this->path] = $depth + 1;

            try {
                return $operation();
            } finally {
                self::$depths[$this->path] = $depth;
            }
        }

        $handle = self::$handles[$this->path] ?? null;

        if ($handle === null) {
            $opened = \fopen($this->path, 'c');

            if ($opened === false) {
                throw new RuntimeException('Unable to open lock coordination file');
            }

            $handle = $opened;
            self::$handles[$this->path] = $handle;
        }

        if (!\flock($handle, \LOCK_EX)) {
            throw new RuntimeException('Unable to acquire lock coordination');
        }

        self::$depths[$this->path] = 1;

        try {
            return $operation();
        } finally {
            self::$depths[$this->path] = 0;
            \flock($handle, \LOCK_UN);
        }
    }
}
