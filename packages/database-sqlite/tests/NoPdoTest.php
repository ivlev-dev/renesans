<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NoPdoTest extends TestCase
{
    #[Test]
    public function driverSourcesDoNotReferencePdo(): void
    {
        $directory = \dirname(__DIR__) . '/src';
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );
        $found = [];

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = (string) \file_get_contents($file->getPathname());

            if (\preg_match('/\bPDO(?:Statement)?\b|pdo_sqlite|PDOException/i', $contents) === 1) {
                $found[] = $file->getPathname();
            }
        }

        $this->assertSame([], $found);
    }

    #[Test]
    public function workerUsesSqlite3Extension(): void
    {
        $worker = (string) \file_get_contents(\dirname(__DIR__) . '/src/Worker/sqlite_worker.php');

        $this->assertStringContainsString('SQLite3', $worker);
        $this->assertStringContainsString('SQLite3Stmt', $worker);
    }
}
