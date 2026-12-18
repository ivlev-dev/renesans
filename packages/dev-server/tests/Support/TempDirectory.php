<?php

declare(strict_types=1);

namespace Renesans\DevServer\Tests\Support;

use RuntimeException;

final class TempDirectory
{
    private readonly string $path;

    public function __construct(string $prefix = 'renesans-dev-server-')
    {
        $path = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(8));
        $base = sys_get_temp_dir() . '/renesans-dev-server-tests';

        if (!is_dir($base) && !mkdir($base, 0777, true) && !is_dir($base)) {
            throw new RuntimeException('Failed to create test base directory');
        }

        $path = $base . '/' . $prefix . bin2hex(random_bytes(8));
        $previous = umask(0);

        try {
            if (!mkdir($path, 0777, true) && !is_dir($path)) {
                throw new RuntimeException('Failed to create temp directory');
            }
        } finally {
            umask($previous);
        }

        $this->path = $path;
    }

    public function path(string $suffix = ''): string
    {
        if ($suffix === '') {
            return $this->path;
        }

        return $this->path . '/' . ltrim($suffix, '/');
    }

    public function write(string $relative, string $content = ''): string
    {
        $path = $this->path($relative);
        $dir = dirname($path);

        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Failed to create directory: %s', $dir));
        }

        file_put_contents($path, $content);

        return $path;
    }

    public function mkdir(string $relative): string
    {
        $path = $this->path($relative);

        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException(sprintf('Failed to create directory: %s', $path));
        }

        return $path;
    }

    public function remove(): void
    {
        if (!is_dir($this->path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var \SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isLink() || $item->isFile()) {
                @unlink($item->getPathname());
            } elseif ($item->isDir()) {
                @rmdir($item->getPathname());
            }
        }

        @rmdir($this->path);
    }

    public function __destruct()
    {
        $this->remove();
    }
}
