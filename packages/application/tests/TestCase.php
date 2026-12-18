<?php

declare(strict_types=1);

namespace Renesans\Application\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;

require_once __DIR__ . '/Fixtures/autoload.php';

abstract class TestCase extends BaseTestCase
{
    /** @var list<string> */
    private array $tempDirectories = [];

    protected function makeTempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-application-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->tempDirectories[] = $path;

        return $path;
    }

    protected function removeDirectory(string $path): void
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
