<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

use RuntimeException;

final class ServerProcess
{
    /** @var resource */
    private mixed $process;

    /** @var resource */
    private mixed $stdout;

    /** @var resource */
    private mixed $stderr;

    private bool $closed = false;

    /**
     * @param resource $process
     * @param resource $stdout
     * @param resource $stderr
     */
    private function __construct(mixed $process, mixed $stdout, mixed $stderr)
    {
        $this->process = $process;
        $this->stdout = $stdout;
        $this->stderr = $stderr;
    }

    /**
     * @param list<string> $args
     */
    public static function start(string $script, array $args, string $cwd): self
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $command = array_merge([PHP_BINARY, $script], $args);
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, $cwd);

        if (!is_resource($process)) {
            throw new RuntimeException('Failed to start benchmark server process');
        }

        if (!isset($pipes[0], $pipes[1], $pipes[2]) || !is_resource($pipes[0]) || !is_resource($pipes[1]) || !is_resource($pipes[2])) {
            proc_terminate($process, SIGKILL);
            proc_close($process);

            throw new RuntimeException('Failed to allocate benchmark server pipes');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return new self($process, $pipes[1], $pipes[2]);
    }

    public function waitUntilReady(float $timeout = 15.0): void
    {
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeout;

        while (microtime(true) < $deadline) {
            $read = [$this->stdout, $this->stderr];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 100_000);

            if ($ready !== false && $ready > 0) {
                foreach ($read as $pipe) {
                    $chunk = (string) stream_get_contents($pipe);

                    if ($pipe === $this->stdout) {
                        $stdout .= $chunk;

                        if (str_contains($stdout, "READY\n")) {
                            return;
                        }
                    } else {
                        $stderr .= $chunk;
                    }
                }
            }

            $status = proc_get_status($this->process);

            if (!$status['running']) {
                $stdout .= (string) stream_get_contents($this->stdout);
                $stderr .= (string) stream_get_contents($this->stderr);
                break;
            }
        }

        throw new RuntimeException('HTTP server did not become ready: ' . trim($stderr . "\n" . $stdout));
    }

    public function stop(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $status = proc_get_status($this->process);

        if ($status['running']) {
            proc_terminate($this->process, SIGTERM);
            $deadline = microtime(true) + 5.0;

            while (microtime(true) < $deadline) {
                if (!proc_get_status($this->process)['running']) {
                    break;
                }

                usleep(50_000);
            }

            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process, SIGKILL);
                usleep(200_000);
            }
        }

        @fclose($this->stdout);
        @fclose($this->stderr);
        proc_close($this->process);
    }

    public function __destruct()
    {
        $this->stop();
    }
}
