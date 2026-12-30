<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Mutex;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\CoroutineRequiredException;
use Renesans\Database\Internal\SqlParameterCompiler;
use Renesans\Database\Result;
use Renesans\Database\Sqlite\Internal\ErrorMapper;
use Renesans\Database\Sqlite\Internal\Protocol;
use Renesans\Database\Sqlite\Internal\ProtocolException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\StreamWatcher;
use Renesans\EventLoop\Timer;

final class SqliteConnection implements ConnectionInterface
{
    private const SHUTDOWN_TIMEOUT_NS = 500_000_000;

    private const STDERR_LIMIT = 8192;

    /** @var resource|null */
    private mixed $process = null;

    /** @var resource|null */
    private mixed $stdin = null;

    /** @var resource|null */
    private mixed $stdout = null;

    /** @var resource|null */
    private mixed $stderr = null;

    private string $readBuffer = '';

    private int $nextRequestId = 0;

    private ?string $lastInsertId = null;

    private int $transactionDepth = 0;

    private ?Coroutine $transactionOwner = null;

    private bool $transactionLockHeld = false;

    private bool $closed = false;

    private readonly Mutex $mutex;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        array $config,
        ?EventLoop $loop = null,
        private readonly float $requestTimeout = 30.0,
    ) {
        unset($loop);
        $this->mutex = new Mutex();
        $encodedConfig = \base64_encode(\json_encode($config, \JSON_THROW_ON_ERROR));
        $command = [
            \PHP_BINARY,
            __DIR__ . '/Worker/sqlite_worker.php',
            $encodedConfig,
        ];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        // Process/signal may already have exited or be unavailable; failure is handled by caller.
        $process = @\proc_open($command, $descriptors, $pipes);

        if (!\is_resource($process)) {
            throw new ConnectionException('Failed to start SQLite worker process');
        }

        // Process/signal may already have exited or be unavailable; failure is handled by caller.
        if (!isset($pipes[0], $pipes[1], $pipes[2])) {
            // Process/signal may already have exited or be unavailable; failure is handled by caller.
            @\proc_terminate($process);
            @\proc_close($process);
            throw new ConnectionException('Failed to open SQLite worker pipes');
        }

        \stream_set_blocking($pipes[0], false);
        \stream_set_blocking($pipes[1], false);
        \stream_set_blocking($pipes[2], false);

        $this->process = $process;
        $this->stdin = $pipes[0];
        $this->stdout = $pipes[1];
        $this->stderr = $pipes[2];
    }

    public function __destruct()
    {
        if (!$this->closed) {
            $this->forceShutdown();
        }
    }

    public function query(string $sql, array $params = []): Result
    {
        return $this->sendQuery($sql, $params);
    }

    public function execute(string $sql, array $params = []): Result
    {
        return $this->sendQuery($sql, $params);
    }

    public function transaction(callable $callback): mixed
    {
        $this->requireCoroutine();
        $current = Coroutine::requireCurrent();
        $startDepth = $this->transactionDepth > 0 && $this->transactionOwner === $current
            ? $this->transactionDepth
            : 0;
        $this->beginTransaction();

        try {
            $result = $callback($this);

            while ($this->transactionDepth > $startDepth && $this->transactionOwner === $current) {
                $this->commit();
            }

            return $result;
        } catch (\Throwable $error) {
            while ($this->transactionDepth > $startDepth && $this->transactionOwner === $current) {
                try {
                    $this->rollBack();
                } catch (\Throwable) {
                    $this->releaseTransactionLock();
                    break;
                }
            }

            throw $error;
        }
    }

    public function beginTransaction(): void
    {
        $this->requireCoroutine();
        $current = Coroutine::requireCurrent();
        $this->assertOpen();

        if ($this->transactionDepth > 0 && $this->transactionOwner === $current) {
            $savepoint = 'sp_' . $this->transactionDepth;
            $this->executeControl('SAVEPOINT ' . $savepoint);
            $this->transactionDepth++;

            return;
        }

        $this->mutex->lock();

        try {
            $this->assertOpen();
            $this->transactionDepth = 1;
            $this->transactionOwner = $current;
            $this->transactionLockHeld = true;
            $this->executeControl('BEGIN');
        } catch (\Throwable $error) {
            if ($this->transactionLockHeld) {
                $this->releaseTransactionLock();
            } else {
                try {
                    $this->mutex->unlock();
                } catch (\Throwable $error) {
                    \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
                }
            }

            throw $error;
        }
    }

    public function commit(): void
    {
        $this->requireCoroutine();
        $current = Coroutine::requireCurrent();
        $this->assertOpen();

        if ($this->transactionDepth === 0) {
            throw new ConnectionException('No active SQLite transaction to commit');
        }

        if ($this->transactionOwner !== $current) {
            throw new ConnectionException('No active SQLite transaction for the current coroutine');
        }

        try {
            if ($this->transactionDepth === 1) {
                $this->executeControl('COMMIT');
                $this->transactionDepth = 0;
            } else {
                $savepoint = 'sp_' . ($this->transactionDepth - 1);
                $this->executeControl('RELEASE SAVEPOINT ' . $savepoint);
                $this->transactionDepth--;
            }
        } catch (\Throwable $error) {
            if ($this->shouldReleaseTransactionLock($error)) {
                $this->releaseTransactionLock();
            }

            throw $error;
        }

        if ($this->transactionDepth === 0) {
            $this->releaseTransactionLock();
        }
    }

    private function shouldReleaseTransactionLock(\Throwable $error): bool
    {
        return $this->transactionDepth === 0 || $error instanceof ConnectionException || $this->isClosed();
    }

    public function rollBack(): void
    {
        $this->requireCoroutine();
        $current = Coroutine::requireCurrent();
        $this->assertOpen();

        if ($this->transactionDepth === 0) {
            throw new ConnectionException('No active SQLite transaction to roll back');
        }

        if ($this->transactionOwner !== $current) {
            throw new ConnectionException('No active SQLite transaction for the current coroutine');
        }

        try {
            if ($this->transactionDepth === 1) {
                $this->executeControl('ROLLBACK');
                $this->transactionDepth = 0;
            } else {
                $savepoint = 'sp_' . ($this->transactionDepth - 1);
                $this->executeControl('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->executeControl('RELEASE SAVEPOINT ' . $savepoint);
                $this->transactionDepth--;
            }
        } catch (\Throwable $error) {
            if ($this->transactionDepth === 0 || $error instanceof ConnectionException || $this->isClosed()) {
                $this->releaseTransactionLock();
            }

            throw $error;
        }

        if ($this->transactionDepth === 0) {
            $this->releaseTransactionLock();
        }
    }

    private function releaseTransactionLock(): void
    {
        $this->transactionDepth = 0;
        $this->transactionOwner = null;

        if ($this->transactionLockHeld) {
            $this->transactionLockHeld = false;

            try {
                $this->mutex->unlock();
            } catch (\Throwable $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }
        }
    }

    private function ownsTransactionLock(): bool
    {
        return $this->transactionDepth > 0
            && $this->transactionOwner === Coroutine::getCurrent()
            && $this->transactionLockHeld;
    }

    public function inTransaction(): bool
    {
        if ($this->transactionDepth === 0) {
            return false;
        }

        $current = Coroutine::getCurrent();

        return $current === null || $this->transactionOwner === $current;
    }

    public function lastInsertId(): ?string
    {
        return $this->lastInsertId;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->releaseTransactionLock();

        if (!\is_resource($this->process)) {
            $this->cleanupResources();
            return;
        }

        if (\is_resource($this->stdin)) {
            $frame = Protocol::encode([
                'id' => ++$this->nextRequestId,
                'op' => 'close',
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            ]);
            @\fwrite($this->stdin, $frame);
            \fclose($this->stdin);
            $this->stdin = null;
        }

        $this->waitForExit();

        if (\is_resource($this->process)) {
            // Process/signal may already have exited or be unavailable; failure is handled by caller.
            $status = @\proc_get_status($this->process);

            // Process/signal may already have exited or be unavailable; failure is handled by caller.
            if ($status['running']) {
                @\proc_terminate($this->process, 15);
            }
        }

        $this->cleanupResources();
    }

    public function getDriverName(): string
    {
        return 'sqlite';
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private function sendQuery(string $sql, array $params): Result
    {
        $this->requireCoroutine();
        $this->assertOpen();
        $compiled = SqlParameterCompiler::compile($sql, $params, false, 'sqlite');
        $ownsLock = $this->ownsTransactionLock();

        if (!$ownsLock) {
            $this->mutex->lock();
        }

        try {
            $this->assertOpen();
            $response = $this->sendRequest([
                'op' => 'query',
                'sql' => $compiled['sql'],
                'params' => $compiled['params'],
            ]);
        } finally {
            if (!$ownsLock) {
                $this->mutex->unlock();
            }
        }

        if (($response['ok'] ?? false) !== true) {
            throw ErrorMapper::fromResponse($response, $sql);
        }

        $rows = $response['rows'] ?? [];

        if (!\is_array($rows)) {
            $this->markBroken();
            throw new ConnectionException('Invalid rows payload from SQLite worker');
        }

        /** @var list<array<string, mixed>> $rows */
        $affectedRows = isset($response['affected']) && \is_numeric($response['affected'])
            ? (int) $response['affected']
            : 0;
        $lastInsertId = isset($response['lastInsertId']) && \is_scalar($response['lastInsertId'])
            ? (string) $response['lastInsertId']
            : null;

        if ($lastInsertId !== null) {
            $this->lastInsertId = $lastInsertId;
        }

        return new Result($rows, $affectedRows, $lastInsertId);
    }

    private function executeControl(string $sql): void
    {
        $ownsLock = $this->ownsTransactionLock();

        if (!$ownsLock) {
            $this->mutex->lock();
        }

        try {
            $this->assertOpen();
            $response = $this->sendRequest([
                'op' => 'query',
                'sql' => $sql,
                'params' => [],
            ]);
        } finally {
            if (!$ownsLock) {
                $this->mutex->unlock();
            }
        }

        if (($response['ok'] ?? false) !== true) {
            throw ErrorMapper::fromResponse($response, $sql);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sendRequest(array $payload): array
    {
        try {
            $id = ++$this->nextRequestId;
            $payload['id'] = $id;
            $deadline = \hrtime(true) + (int) ($this->requestTimeout * 1_000_000_000.0);
            $frame = Protocol::encode($payload);
            $this->writeAll($frame, $deadline);
            $response = $this->readMessage($deadline);

            if ((int) ($response['id'] ?? -1) !== $id) {
                throw new ConnectionException('SQLite worker response id mismatch');
            }

            return $response;
        } catch (ProtocolException $error) {
            $this->markBroken();
            throw new ConnectionException($error->getMessage(), 0, $error);
        } catch (ConnectionException $error) {
            $this->markBroken();
            throw $error;
        }
    }

    private function writeAll(string $data, int $deadline): void
    {
        $stdin = $this->stdin;
        if (!\is_resource($stdin)) {
            throw new ConnectionException('SQLite worker input pipe is closed');
        }

        $length = \strlen($data);
        $offset = 0;

        while ($offset < $length) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @\fwrite($stdin, \substr($data, $offset));

            if ($written === false) {
                throw new ConnectionException('Failed to write to SQLite worker' . $this->stderrSummary());
            }

            if ($written === 0) {
                $this->awaitStream(false, $stdin, $deadline);
                continue;
            }

            $offset += $written;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readMessage(int $deadline): array
    {
        while (true) {
            if (!\is_resource($this->stdout)) {
                throw new ConnectionException('SQLite worker output pipe is closed');
            }

            $parsed = Protocol::tryParse($this->readBuffer);

            if ($parsed !== null) {
                $this->readBuffer = $parsed['remainder'];
                return $parsed['message'];
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $chunk = @\fread($this->stdout, 65_536);

            if ($chunk === false) {
                throw new ConnectionException('Failed to read from SQLite worker' . $this->stderrSummary());
            }

            if ($chunk === '') {
                if (\feof($this->stdout)) {
                    throw new ConnectionException('SQLite worker terminated unexpectedly' . $this->stderrSummary());
                }

                $this->awaitStream(true, $this->stdout, $deadline);
                continue;
            }

            $this->readBuffer .= $chunk;
        }
    }

    /**
     * @param resource $stream
     */
    private function awaitStream(bool $readable, mixed $stream, int $deadline): void
    {
        if (\hrtime(true) >= $deadline) {
            throw new ConnectionException('SQLite request timed out');
        }

        $coroutine = Coroutine::requireCurrent();
        $loop = $coroutine->getLoop();
        $remaining = \max(0.001, ($deadline - \hrtime(true)) / 1_000_000_000.0);
        $state = new class () {
            public bool $active = true;
            public ?StreamWatcher $watcher = null;
            public ?Timer $timer = null;
        };
        $callback = static function (mixed $stream, StreamWatcher $streamWatcher) use (
            $state,
            $coroutine,
        ): void {
            if (!$state->active) {
                return;
            }

            $state->active = false;
            $state->timer?->cancel();

            $streamWatcher->cancel();
            $coroutine->resume(null);
        };
        $state->watcher = $readable
            ? $loop->onReadable($stream, $callback, true)
            : $loop->onWritable($stream, $callback, true);
        $state->timer = $loop->delay(
            $remaining,
            static function () use ($state, $coroutine): void {
                if (!$state->active) {
                    return;
                }

                $state->active = false;
                $state->watcher?->cancel();

                $coroutine->resumeWithError(new ConnectionException('SQLite request timed out'));
            },
        );
        $onCancel = static function () use ($state): void {
            if (!$state->active) {
                return;
            }

            $state->active = false;
            $state->watcher?->cancel();
            $state->timer?->cancel();
        };

        try {
            Coroutine::suspend($onCancel);
        } catch (OperationCancelledException) {
            throw new ConnectionException('SQLite request timed out');
        } finally {
            if ($state->active) {
                $state->active = false;
                $state->watcher?->cancel();
                $state->timer?->cancel();
            }
        }
    }

    private function waitForExit(): void
    {
        if (!\is_resource($this->process)) {
            return;
        }

        $deadline = \hrtime(true) + self::SHUTDOWN_TIMEOUT_NS;
        $process = $this->process;
        if (!\is_resource($process)) {
            return;
        }

        $stdout = $this->stdout;
        if (Coroutine::getCurrent() !== null && \is_resource($stdout)) {
            while (true) {
                // Process/signal may already have exited or be unavailable; failure is handled by caller.
                $status = @\proc_get_status($process);

                if ($status['running'] === false) {
                    return;
                }

                if (\hrtime(true) >= $deadline) {
                    return;
                }

                try {
                    $this->awaitStream(true, $stdout, $deadline);
                } catch (ConnectionException) {
                    return;
                }

                while (\is_resource($stdout)) {
                    // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
                    $chunk = @\fread($stdout, 65_536);

                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                }
            }
        }

        while (\hrtime(true) < $deadline) {
            // Process/signal may already have exited or be unavailable; failure is handled by caller.
            $status = @\proc_get_status($process);

            if ($status['running'] === false) {
                return;
            }

            \usleep(1000);
        }
    }

    private function markBroken(): void
    {
        if ($this->closed) {
            return;
        }

        $this->forceShutdown();
    }

    private function forceShutdown(): void
    {
        $this->closed = true;
        $this->releaseTransactionLock();

        if (\is_resource($this->stdin)) {
            \fclose($this->stdin);
            $this->stdin = null;
        }

        if (\is_resource($this->process)) {
            // Process/signal may already have exited or be unavailable; failure is handled by caller.
            $status = @\proc_get_status($this->process);

            // Process/signal may already have exited or be unavailable; failure is handled by caller.
            if ($status['running']) {
                @\proc_terminate($this->process, 15);
            }
        }

        $this->cleanupResources();
    }

    private function cleanupResources(): void
    {
        if (\is_resource($this->stdin)) {
            \fclose($this->stdin);
        }

        if (\is_resource($this->stdout)) {
            \fclose($this->stdout);
        }

        if (\is_resource($this->stderr)) {
            \fclose($this->stderr);
        }

        // Process/signal may already have exited or be unavailable; failure is handled by caller.
        if (\is_resource($this->process)) {
            @\proc_close($this->process);
        }

        $this->stdin = null;
        $this->stdout = null;
        $this->stderr = null;
        $this->process = null;
        $this->readBuffer = '';
    }

    private function stderrSummary(): string
    {
        if (!\is_resource($this->stderr)) {
            return '';
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $contents = @\stream_get_contents($this->stderr, self::STDERR_LIMIT);

        if (!\is_string($contents) || \trim($contents) === '') {
            return '';
        }

        return ': ' . \trim($contents);
    }

    private function assertOpen(): void
    {
        if ($this->closed || !\is_resource($this->process)) {
            throw new ConnectionException('SQLite connection is closed');
        }
    }

    private function requireCoroutine(): void
    {
        if (Coroutine::getCurrent() === null) {
            throw new CoroutineRequiredException('SQLite operation must be called inside a coroutine');
        }
    }
}
