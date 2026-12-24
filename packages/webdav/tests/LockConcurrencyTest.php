<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use PHPUnit\Framework\TestCase;

final class LockConcurrencyTest extends TestCase
{
    public function testConcurrentExclusiveLockRequestsAllowOnlyOneLock(): void
    {
        $directory = \sys_get_temp_dir() . '/renesans-webdav-race-' . \bin2hex(\random_bytes(8));
        $created = \mkdir($directory, 0700, true);
        $this->assertTrue($created);

        try {
            $worker = $directory . '/worker.php';
            $written = \file_put_contents($worker, $this->workerScript());
            $this->assertNotFalse($written);
            $processes = [];

            for ($index = 0; $index < 2; $index++) {
                $descriptors = [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ];
                $pipes = [];
                $process = \proc_open(
                    [\PHP_BINARY, $worker, $directory, (string) $index],
                    $descriptors,
                    $pipes,
                );
                $this->assertIsResource($process);
                \fclose($pipes[0]);
                $processes[] = ['process' => $process, 'pipes' => $pipes];
            }

            $deadline = \microtime(true) + 10.0;

            while (
                !\is_file($directory . '/ready-0')
                || !\is_file($directory . '/ready-1')
            ) {
                if (\microtime(true) >= $deadline) {
                    $this->fail('Concurrent lock workers did not become ready');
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

            $results = [];
            $first = @\file_get_contents($directory . '/result-0');
            $second = @\file_get_contents($directory . '/result-1');
            $this->assertIsString($first);
            $this->assertIsString($second);
            $results[] = \trim($first);
            $results[] = \trim($second);
            \sort($results);
            $this->assertSame(['200', '423'], $results);
        } finally {
            $files = \glob($directory . '/*');
            $paths = $files === false ? [] : $files;

            foreach ($paths as $path) {
                if (\is_file($path) || \is_link($path)) {
                    @\unlink($path);
                }
            }

            @\rmdir($directory);
        }
    }

    private function workerScript(): string
    {
        $autoload = \dirname(__DIR__, 3) . '/vendor/autoload.php';

        return '<?php' . "\n"
            . 'declare(strict_types=1);' . "\n"
            . 'require ' . \var_export($autoload, true) . ';' . "\n"
            . 'use Renesans\\Http\\Message\\ServerRequest;' . "\n"
            . 'use Renesans\\Http\\Message\\Uri;' . "\n"
            . 'use Renesans\\WebDav\\DavServer;' . "\n"
            . 'use Renesans\\WebDav\\Tests\\Support\\FileBackedLockStore;' . "\n"
            . 'use Renesans\\WebDav\\Tests\\Support\\InMemoryDavBackend;' . "\n"
            . '$directory = (string) $argv[1];' . "\n"
            . '$index = (string) $argv[2];' . "\n"
            . '$ready = $directory . "/ready-" . $index;' . "\n"
            . 'if (@touch($ready) === false) { exit(2); }' . "\n"
            . '$deadline = microtime(true) + 10.0;' . "\n"
            . 'while (!is_file($directory . "/go")) {' . "\n"
            . '    if (microtime(true) >= $deadline) { exit(2); }' . "\n"
            . '    usleep(1000);' . "\n"
            . '}' . "\n"
            . '$backend = new InMemoryDavBackend();' . "\n"
            . '$backend->seedFile("/race.txt", "data");' . "\n"
            . '$store = new FileBackedLockStore($directory, 200000);' . "\n"
            . '$server = new DavServer($backend, null, $store);' . "\n"
            . '$body = "<d:lockinfo xmlns:d=\"DAV:\"><d:lockscope><d:exclusive/></d:lockscope>"' . "\n"
            . '    . "<d:locktype><d:write/></d:locktype></d:lockinfo>";' . "\n"
            . '$request = new ServerRequest("LOCK", new Uri("/race.txt"), ["Host" => "localhost"], $body);' . "\n"
            . '$response = $server->handle($request);' . "\n"
            . '$result = $directory . "/result-" . $index;' . "\n"
            . 'if (@file_put_contents($result, (string) $response->getStatusCode()) === false) { exit(2); }' . "\n"
            . 'exit(0);' . "\n";
    }
}
