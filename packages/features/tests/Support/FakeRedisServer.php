<?php

declare(strict_types=1);

namespace Renesans\Features\Tests\Support;

use RuntimeException;

final class FakeRedisServer
{
    /**
     * @var resource|null
     */
    private mixed $process = null;

    /**
     * @var array<int, resource>
     */
    private array $pipes = [];

    private int $port = 0;

    public function __construct()
    {
        $script = __DIR__ . '/fake_redis_server.php';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open([PHP_BINARY, $script], $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start fake Redis server');
        }

        $this->process = $process;
        $this->pipes = $pipes;
        stream_set_timeout($pipes[1], 3);
        $line = fgets($pipes[1]);

        if (!is_string($line) || trim($line) === '') {
            $error = stream_get_contents($pipes[2]);
            $this->stop();
            throw new RuntimeException('Fake Redis server failed to start: ' . (is_string($error) ? $error : ''));
        }

        $this->port = (int) trim($line);
    }

    public function port(): int
    {
        return $this->port;
    }

    public function stop(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }

        $this->pipes = [];

        if (is_resource($this->process)) {
            @proc_terminate($this->process);
            @proc_close($this->process);
        }

        $this->process = null;
    }

    public function __destruct()
    {
        $this->stop();
    }
}
