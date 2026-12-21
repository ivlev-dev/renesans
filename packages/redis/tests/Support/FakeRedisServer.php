<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests\Support;

use RuntimeException;

final class FakeRedisServer
{
    /** @var resource|null */
    private mixed $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private int $port = 0;

    public readonly string $unixSocket;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $this->unixSocket = \is_string($config['unix_socket'] ?? null) ? $config['unix_socket'] : '';
        $script = __DIR__ . '/fake_redis_server.php';
        $encoded = \json_encode($config, \JSON_THROW_ON_ERROR);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = \proc_open([\PHP_BINARY, $script, $encoded], $descriptors, $pipes, null, null, ['bypass_shell' => true]);

        if (!\is_resource($process)) {
            throw new RuntimeException('Unable to start fake Redis server');
        }

        $this->process = $process;
        $this->pipes = $pipes;

        if (isset($this->pipes[0]) && \is_resource($this->pipes[0])) {
            \fclose($this->pipes[0]);
            unset($this->pipes[0]);
        }

        \stream_set_blocking($this->pipes[1], false);
        \stream_set_blocking($this->pipes[2], false);
        $output = '';
        $deadline = \microtime(true) + 5.0;

        while (\microtime(true) < $deadline && !\str_contains($output, "\n")) {
            $read = [$this->pipes[1]];
            $write = null;
            $except = null;
            $selected = @\stream_select($read, $write, $except, 0, 100_000);

            if ($selected === false) {
                break;
            }

            if ($selected > 0) {
                $chunk = \fread($this->pipes[1], 1024);

                if (\is_string($chunk) && $chunk !== '') {
                    $output .= $chunk;
                } elseif (\feof($this->pipes[1])) {
                    break;
                }
            }
        }

        $line = \strtok($output, "\n");

        if ($line === false || \trim($line) === '') {
            $stderr = isset($this->pipes[2]) && \is_resource($this->pipes[2])
                ? (string) \stream_get_contents($this->pipes[2])
                : '';
            $this->stop();

            throw new RuntimeException('Fake Redis server failed to start: ' . $stderr);
        }

        $line = \trim($line);

        if ($line !== 'unix') {
            if (!\ctype_digit($line)) {
                $this->stop();
                throw new RuntimeException('Fake Redis server returned an invalid port');
            }

            $this->port = (int) $line;
        }
    }

    public function port(): int
    {
        return $this->port;
    }

    public function stop(): void
    {
        foreach ($this->pipes as $pipe) {
            if (\is_resource($pipe)) {
                @\fclose($pipe);
            }
        }

        $this->pipes = [];

        if (\is_resource($this->process)) {
            @\proc_terminate($this->process);
            @\proc_close($this->process);
        }

        $this->process = null;

        if ($this->unixSocket !== '' && \file_exists($this->unixSocket)) {
            @\unlink($this->unixSocket);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
