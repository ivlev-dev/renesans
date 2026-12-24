<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DistributedLockConcurrencyTest extends TestCase
{
    #[Test]
    public function fileLockStoreTransactionSerializesReadModifyWriteAcrossProcesses(): void
    {
        $directory = $this->createDirectory();
        $storeDirectory = $directory . '/store';
        $this->assertTrue(\mkdir($storeDirectory, 0700, true));

        try {
            $worker = $directory . '/worker.php';
            $written = \file_put_contents($worker, $this->transactionWorkerScript());
            $this->assertNotFalse($written);
            $counterPath = $directory . '/counter.txt';
            $this->assertNotFalse(\file_put_contents($counterPath, '0'));

            $this->runWorkers($worker, $directory, $storeDirectory, 2);

            $this->assertSame('2', \trim((string) \file_get_contents($counterPath)));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    #[Test]
    public function fileLockStoreSerializesExclusiveLockCreationWithoutLocalMutexCoordination(): void
    {
        $directory = $this->createDirectory();
        $storeDirectory = $directory . '/store';
        $this->assertTrue(\mkdir($storeDirectory, 0700, true));

        try {
            $worker = $directory . '/worker.php';
            $written = \file_put_contents($worker, $this->lockWorkerScript());
            $this->assertNotFalse($written);

            $this->runWorkers($worker, $directory, $storeDirectory, 2);

            $results = [];

            for ($index = 0; $index < 2; $index++) {
                $content = @\file_get_contents($directory . '/result-' . $index);
                $this->assertIsString($content);
                $results[] = \trim($content);
            }

            \sort($results);
            $this->assertSame(['200', '423'], $results);
        } finally {
            $this->removeDirectory($directory);
        }
    }

    private function createDirectory(): string
    {
        $directory = \sys_get_temp_dir() . '/renesans-webdav-dist-' . \bin2hex(\random_bytes(8));
        $this->assertTrue(\mkdir($directory, 0700, true));

        return $directory;
    }

    private function runWorkers(string $worker, string $directory, string $storeDirectory, int $count): void
    {
        $processes = [];

        for ($index = 0; $index < $count; $index++) {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $pipes = [];
            $process = \proc_open(
                [\PHP_BINARY, $worker, $directory, $storeDirectory, (string) $index],
                $descriptors,
                $pipes,
            );
            $this->assertIsResource($process);
            \fclose($pipes[0]);
            $processes[] = ['process' => $process, 'pipes' => $pipes];
        }

        $deadline = \microtime(true) + 10.0;

        while (true) {
            $ready = true;

            for ($index = 0; $index < $count; $index++) {
                if (!\is_file($directory . '/ready-' . $index)) {
                    $ready = false;
                    break;
                }
            }

            if ($ready) {
                break;
            }

            if (\microtime(true) >= $deadline) {
                $this->fail('Distributed lock workers did not become ready');
            }

            \usleep(10000);
        }

        \touch($directory . '/go');

        foreach ($processes as $entry) {
            $stdout = \stream_get_contents($entry['pipes'][1]);
            $stderr = \stream_get_contents($entry['pipes'][2]);
            \fclose($entry['pipes'][1]);
            \fclose($entry['pipes'][2]);
            $status = \proc_close($entry['process']);
            $this->assertSame(0, $status, (string) $stdout . (string) $stderr);
        }
    }

    private function transactionWorkerScript(): string
    {
        $autoload = \dirname(__DIR__, 3) . '/vendor/autoload.php';

        return '<?php' . "\n"
            . 'declare(strict_types=1);' . "\n"
            . 'require ' . \var_export($autoload, true) . ';' . "\n"
            . 'use Renesans\\WebDav\\FileLockStore;' . "\n"
            . '$directory = (string) $argv[1];' . "\n"
            . '$storeDirectory = (string) $argv[2];' . "\n"
            . '$index = (string) $argv[3];' . "\n"
            . '$ready = $directory . "/ready-" . $index;' . "\n"
            . 'if (@touch($ready) === false) { exit(2); }' . "\n"
            . '$deadline = microtime(true) + 10.0;' . "\n"
            . 'while (!is_file($directory . "/go")) {' . "\n"
            . '    if (microtime(true) >= $deadline) { exit(2); }' . "\n"
            . '    usleep(1000);' . "\n"
            . '}' . "\n"
            . '$store = new FileLockStore($storeDirectory);' . "\n"
            . '$counterPath = $directory . "/counter.txt";' . "\n"
            . '$store->transaction(static function () use ($counterPath): void {' . "\n"
            . '    $value = (int) trim((string) file_get_contents($counterPath));' . "\n"
            . '    usleep(150000);' . "\n"
            . '    if (file_put_contents($counterPath, (string) ($value + 1)) === false) {' . "\n"
            . '        throw new RuntimeException("counter write failed");' . "\n"
            . '    }' . "\n"
            . '});' . "\n"
            . 'exit(0);' . "\n";
    }

    private function lockWorkerScript(): string
    {
        $autoload = \dirname(__DIR__, 3) . '/vendor/autoload.php';

        return '<?php' . "\n"
            . 'declare(strict_types=1);' . "\n"
            . 'require ' . \var_export($autoload, true) . ';' . "\n"
            . 'use Renesans\\WebDav\\Exceptions\\LockedException;' . "\n"
            . 'use Renesans\\WebDav\\FileLockStore;' . "\n"
            . 'use Renesans\\WebDav\\Internal\\FileMutex;' . "\n"
            . 'use Renesans\\WebDav\\Lock;' . "\n"
            . 'use Renesans\\WebDav\\LockManager;' . "\n"
            . 'use Renesans\\WebDav\\LockScope;' . "\n"
            . '$directory = (string) $argv[1];' . "\n"
            . '$storeDirectory = (string) $argv[2];' . "\n"
            . '$index = (string) $argv[3];' . "\n"
            . '$ready = $directory . "/ready-" . $index;' . "\n"
            . 'if (@touch($ready) === false) { exit(2); }' . "\n"
            . '$deadline = microtime(true) + 10.0;' . "\n"
            . 'while (!is_file($directory . "/go")) {' . "\n"
            . '    if (microtime(true) >= $deadline) { exit(2); }' . "\n"
            . '    usleep(1000);' . "\n"
            . '}' . "\n"
            . '$store = new FileLockStore($storeDirectory);' . "\n"
            . '$mutex = new FileMutex($directory . "/local-" . $index . ".lock");' . "\n"
            . '$manager = new LockManager($store, 60, 300, $mutex);' . "\n"
            . '$result = "200";' . "\n"
            . 'try {' . "\n"
            . '    $manager->create("/race.txt", LockScope::Exclusive, Lock::DEPTH_ZERO, "");' . "\n"
            . '} catch (LockedException) {' . "\n"
            . '    $result = "423";' . "\n"
            . '}' . "\n"
            . '$path = $directory . "/result-" . $index;' . "\n"
            . 'if (file_put_contents($path, $result) === false) { exit(2); }' . "\n"
            . 'exit(0);' . "\n";
    }

    private function removeDirectory(string $directory): void
    {
        if (!\is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }

            if ($item->isDir() && !$item->isLink()) {
                @\rmdir($item->getPathname());
                continue;
            }

            @\unlink($item->getPathname());
        }

        @\rmdir($directory);
    }
}
