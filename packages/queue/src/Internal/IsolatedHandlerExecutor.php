<?php

declare(strict_types=1);

namespace Renesans\Queue\Internal;

use JsonException;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Future;
use Renesans\Coroutine\Internal\CoroutineContext;
use Renesans\Queue\Exception\IsolatedHandlerException;
use Renesans\Queue\Exception\QueueException;
use Renesans\Queue\JobHandlerInterface;
use Renesans\Queue\QueueMessage;

use function Renesans\Coroutine\delay;

final class IsolatedHandlerExecutor
{
    private const float POLL_INTERVAL = 0.01;

    public static function isAvailable(): bool
    {
        return function_exists('pcntl_fork')
            && function_exists('pcntl_waitpid')
            && function_exists('pcntl_wexitstatus')
            && function_exists('pcntl_wifexited')
            && function_exists('pcntl_wifsignaled')
            && function_exists('pcntl_wtermsig')
            && defined('WNOHANG');
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function execute(JobHandlerInterface|callable $handler, array $payload, QueueMessage $message): void
    {
        if (!self::isAvailable()) {
            throw new QueueException('Isolated handler execution requires the pcntl extension');
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($pair === false) {
            throw new IsolatedHandlerException(
                QueueException::class,
                'Unable to create isolated handler IPC socket',
            );
        }

        [$parentSocket, $childSocket] = $pair;
        $pid = pcntl_fork();

        if ($pid === -1) {
            fclose($parentSocket);
            fclose($childSocket);

            throw new IsolatedHandlerException(
                QueueException::class,
                'Unable to fork isolated handler process',
            );
        }

        if ($pid === 0) {
            fclose($parentSocket);
            self::runChild($childSocket, $handler, $payload, $message);
        }

        fclose($childSocket);
        $collected = $this->collectResult($parentSocket, $pid);
        $error = self::parseResult($collected['buffer'], $collected['status']);

        if ($error !== null) {
            throw new IsolatedHandlerException($error['class'], $error['message']);
        }
    }

    /**
     * @param resource $socket
     * @param array<string, mixed> $payload
     */
    private static function runChild(
        mixed $socket,
        JobHandlerInterface|callable $handler,
        array $payload,
        QueueMessage $message,
    ): never {
        $frame = null;

        try {
            $fiber = \Fiber::getCurrent();

            if ($fiber !== null) {
                CoroutineContext::unbind($fiber);
            }

            $result = $handler instanceof JobHandlerInterface
                ? $handler->handle($payload, $message)
                : $handler($payload, $message);

            if ($result instanceof Future) {
                throw new QueueException(
                    'Isolated job handlers must return synchronously; Future results are not supported in isolated mode',
                );
            }

            $frame = self::encodeFrame(['status' => 'ok']);
        } catch (\Throwable $error) {
            $frame = self::encodeFrame([
                'status' => 'error',
                'class' => $error::class,
                'message' => $error->getMessage(),
            ]);
        }

        self::writeAll($socket, $frame);
        fflush($socket);
        fclose($socket);
        self::terminateChild();
    }

    /**
     * @param resource $socket
     * @return array{buffer: string, status: int}
     */
    private function collectResult(mixed $socket, int $pid): array
    {
        stream_set_blocking($socket, false);
        $buffer = '';
        $status = 0;

        try {
            while (true) {
                $chunk = fread($socket, 65536);

                if (is_string($chunk) && $chunk !== '') {
                    $buffer .= $chunk;
                }

                $result = pcntl_waitpid($pid, $status, WNOHANG);

                if ($result === $pid) {
                    break;
                }

                if ($result === -1) {
                    if (
                        function_exists('pcntl_get_last_error')
                        && defined('PCNTL_EINTR')
                        && pcntl_get_last_error() === PCNTL_EINTR
                    ) {
                        continue;
                    }

                    throw new IsolatedHandlerException(
                        QueueException::class,
                        'Unable to wait for isolated handler process',
                    );
                }

                if (Coroutine::getCurrent() !== null) {
                    delay(self::POLL_INTERVAL);
                } else {
                    usleep((int) (self::POLL_INTERVAL * 1_000_000));
                }
            }

            while (true) {
                $chunk = fread($socket, 65536);

                if (!is_string($chunk) || $chunk === '') {
                    break;
                }

                $buffer .= $chunk;
            }
        } finally {
            fclose($socket);
        }

        return [
            'buffer' => $buffer,
            'status' => $status,
        ];
    }

    /**
     * @return array{class: string, message: string}|null
     */
    private static function parseResult(string $buffer, int $status): ?array
    {
        if (strlen($buffer) < 4) {
            throw new IsolatedHandlerException(
                QueueException::class,
                'Isolated handler exited without a result (' . self::describeStatus($status) . ')',
            );
        }

        $header = unpack('Nlength', substr($buffer, 0, 4));

        if ($header === false) {
            throw new IsolatedHandlerException(
                QueueException::class,
                'Invalid isolated handler result frame',
            );
        }

        $length = $header['length'];
        $payload = substr($buffer, 4, $length);

        if (strlen($payload) !== $length) {
            throw new IsolatedHandlerException(
                QueueException::class,
                'Truncated isolated handler result frame',
            );
        }

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new IsolatedHandlerException(
                QueueException::class,
                'Invalid isolated handler result payload',
            );
        }

        if (!is_array($decoded) || !isset($decoded['status']) || !is_string($decoded['status'])) {
            throw new IsolatedHandlerException(
                QueueException::class,
                'Invalid isolated handler result payload',
            );
        }

        if ($decoded['status'] === 'ok') {
            return null;
        }

        if (
            $decoded['status'] === 'error'
            && isset($decoded['class'])
            && is_string($decoded['class'])
            && isset($decoded['message'])
            && is_string($decoded['message'])
        ) {
            return [
                'class' => $decoded['class'],
                'message' => $decoded['message'],
            ];
        }

        throw new IsolatedHandlerException(
            QueueException::class,
            'Invalid isolated handler result payload',
        );
    }

    private static function describeStatus(int $status): string
    {
        if (function_exists('pcntl_wifexited') && pcntl_wifexited($status)) {
            return 'exit code ' . pcntl_wexitstatus($status);
        }

        if (function_exists('pcntl_wifsignaled') && pcntl_wifsignaled($status)) {
            return 'signal ' . pcntl_wtermsig($status);
        }

        return 'raw status ' . $status;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encodeFrame(array $data): string
    {
        $encoded = json_encode(
            $data,
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        if ($encoded === false) {
            $encoded = '{"status":"error","class":"' . QueueException::class . '","message":"Unable to encode isolated handler result"}';
        }

        return pack('N', strlen($encoded)) . $encoded;
    }

    /**
     * @param resource $socket
     */
    private static function writeAll(mixed $socket, string $frame): void
    {
        $offset = 0;
        $length = strlen($frame);

        while ($offset < $length) {
            $written = @fwrite($socket, substr($frame, $offset));

            if ($written === false || $written === 0) {
                return;
            }

            $offset += $written;
        }
    }

    private static function terminateChild(): never
    {
        if (
            function_exists('posix_kill')
            && function_exists('posix_getpid')
            && defined('SIGKILL')
        ) {
            posix_kill(posix_getpid(), SIGKILL);
        }

        exit(0);
    }
}
