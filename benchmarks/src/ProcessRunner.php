<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class ProcessRunner
{
    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @return array{exit:int,stdout:string,stderr:string,timed_out:bool}
     */
    public static function run(array $command, string $cwd, ?float $timeout = null, array $env = []): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $environment = null;

        if ($env !== []) {
            $current = getenv();
            $environment = array_merge($current, $env);
        }

        $process = proc_open($command, $descriptors, $pipes, $cwd, $environment);

        if (!is_resource($process)) {
            return ['exit' => 1, 'stdout' => '', 'stderr' => 'failed to start process', 'timed_out' => false];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $deadline = $timeout !== null ? microtime(true) + $timeout : null;

        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 100_000);

            if ($ready !== false && $ready > 0) {
                foreach ($read as $pipe) {
                    $chunk = (string) stream_get_contents($pipe);

                    if ($pipe === $pipes[1]) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                }
            }

            $status = proc_get_status($process);

            if (!$status['running']) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                break;
            }

            if ($deadline !== null && microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process, SIGTERM);

                for ($i = 0; $i < 5; $i++) {
                    usleep(100_000);
                    if (!proc_get_status($process)['running']) {
                        break;
                    }
                }

                if (proc_get_status($process)['running']) {
                    proc_terminate($process, SIGKILL);
                    usleep(200_000);
                }

                $stderr .= "\n[runner] timeout after {$timeout}s";
                break;
            }
        }

        $stdout .= (string) @stream_get_contents($pipes[1]);
        $stderr .= (string) @stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_get_status($process);
        $exit = $status['running'] ? 124 : $status['exitcode'];
        proc_close($process);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => $timedOut];
    }
}
