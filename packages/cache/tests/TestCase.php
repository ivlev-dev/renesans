<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\Loop;
use Time\Duration;

abstract class TestCase extends BaseTestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        Loop::reset();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        Loop::reset();

        foreach ($this->paths as $path) {
            $this->removePath($path);
        }

        $this->paths = [];
        parent::tearDown();
    }

    protected function makeTempDirectory(string $prefix = 'renesans-cache-'): string
    {
        $path = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(8));

        if (!mkdir($path, 0777, true) && !is_dir($path)) {
            throw new \RuntimeException(sprintf('Unable to create temporary directory: %s', $path));
        }

        $this->paths[] = $path;

        return $path;
    }

    protected function trackPath(string $path): string
    {
        $this->paths[] = $path;

        return $path;
    }

    protected function removePath(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            @chmod($path, 0777);
            $entries = @scandir($path);

            if ($entries !== false) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }

                    $this->removePath($path . '/' . $entry);
                }
            }

            @rmdir($path);

            return;
        }

        if (is_link($path)) {
            @unlink($path);

            return;
        }

        if (file_exists($path)) {
            @chmod($path, 0666);
            @unlink($path);
        }
    }

    protected function runCoroutine(callable $callback): mixed
    {
        if (Coroutine::getCurrent() !== null) {
            return $callback();
        }

        $loop = Loop::get();
        $future = Coroutine::createOn($loop, $callback)->getFuture();

        while (true) {
            $loop->runOnce(Duration::fromMilliseconds(10));

            if ($future->isSettled()) {
                break;
            }

            if ($loop->isIdle()) {
                throw new \RuntimeException('Event loop became idle before the coroutine completed');
            }
        }

        return $future->await();
    }
}
