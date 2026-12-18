<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;

require_once __DIR__ . '/Fixtures/autoload.php';

abstract class TestCase extends BaseTestCase
{
    /** @var list<string> */
    private array $tempDirectories = [];

    protected function makeTempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-console-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->tempDirectories[] = $path;

        return $path;
    }

    /**
     * @return array{stdout: resource, stderr: resource}
     */
    protected function makeStreams(): array
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');

        if (!is_resource($stdout) || !is_resource($stderr)) {
            $this->fail('Unable to open memory streams');
        }

        return ['stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @param array{stdout: resource, stderr: resource} $streams
     */
    protected function closeStreams(array $streams): void
    {
        foreach ($streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    protected function streamContents(mixed $stream): string
    {
        if (!is_resource($stream)) {
            return '';
        }

        rewind($stream);
        $contents = stream_get_contents($stream);

        return is_string($contents) ? $contents : '';
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $full = $path . '/' . $entry;

            if (is_dir($full) && !is_link($full)) {
                $this->removeDirectory($full);
            } else {
                unlink($full);
            }
        }

        rmdir($path);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirectories as $directory) {
            $this->removeDirectory($directory);
        }

        $this->tempDirectories = [];
        parent::tearDown();
    }
}
