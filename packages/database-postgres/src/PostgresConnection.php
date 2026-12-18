<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Mutex;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Internal\SqlParameterCompiler;
use Renesans\Database\Postgres\Internal\ErrorMapper;
use Renesans\Database\Postgres\Internal\Io;
use Renesans\Database\Postgres\Internal\Protocol;
use Renesans\Database\Postgres\Internal\Scram;
use Renesans\Database\Postgres\Internal\TypeCodec;
use Renesans\Database\Result;
use Renesans\EventLoop\EventLoop;

final class PostgresConnection implements ConnectionInterface
{
    /** @var resource|null */
    private mixed $stream;

    private bool $closed = false;

    private string $buffer = '';

    private int $bufferOffset = 0;

    private readonly Mutex $mutex;

    private int $transactionDepth = 0;

    /** @var list<string> */
    private array $savepoints = [];

    private string $transactionStatus = 'I';

    /**
     * @param resource $stream
     */
    private function __construct(
        mixed $stream,
        EventLoop $loop,
        private readonly float $requestTimeout,
    ) {
        unset($loop);
        $this->stream = $stream;
        $this->mutex = new Mutex();
    }

    /**
     * @param resource $stream
     */
    public static function open(
        mixed $stream,
        EventLoop $loop,
        string $user,
        string $password,
        string $database,
        string $applicationName,
        float $requestTimeout,
    ): self {
        if (!\is_resource($stream)) {
            throw new ConnectionException('PostgreSQL stream must be a valid resource');
        }

        $connection = new self($stream, $loop, $requestTimeout);

        try {
            $connection->startup($user, $password, $database, $applicationName);
        } catch (\Throwable $error) {
            $connection->close();
            throw $error;
        }

        return $connection;
    }

    public function query(string $sql, array $params = []): Result
    {
        return $this->runDirect($sql, $params);
    }

    public function execute(string $sql, array $params = []): Result
    {
        return $this->runDirect($sql, $params);
    }

    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
        } catch (\Throwable $error) {
            try {
                $this->rollBack();
            } catch (\Throwable) {
            }

            throw $error;
        }

        $this->commit();

        return $result;
    }

    public function beginTransaction(): void
    {
        $this->runLocked(function (): void {
            $deadline = $this->deadline($this->requestTimeout);

            if ($this->transactionDepth === 0) {
                $this->sendQuery('BEGIN', [], $deadline);
                $this->transactionDepth = 1;
                $this->savepoints = [];

                return;
            }

            $name = 'sp_' . $this->transactionDepth;
            $this->sendQuery('SAVEPOINT ' . $name, [], $deadline);
            $this->savepoints[] = $name;
            $this->transactionDepth++;
        });
    }

    public function commit(): void
    {
        $this->runLocked(function (): void {
            if ($this->transactionDepth === 0) {
                return;
            }

            $deadline = $this->deadline($this->requestTimeout);

            if ($this->transactionDepth === 1) {
                $this->sendQuery('COMMIT', [], $deadline);
                $this->transactionDepth = 0;
                $this->savepoints = [];

                return;
            }

            $name = \end($this->savepoints);

            if (!\is_string($name)) {
                throw new ConnectionException('Transaction savepoint state is corrupted');
            }

            $this->sendQuery('RELEASE SAVEPOINT ' . $name, [], $deadline);
            \array_pop($this->savepoints);
            $this->transactionDepth--;
        });
    }

    public function rollBack(): void
    {
        $this->runLocked(function (): void {
            if ($this->transactionDepth === 0) {
                return;
            }

            $deadline = $this->deadline($this->requestTimeout);

            if ($this->transactionDepth === 1) {
                $this->sendQuery('ROLLBACK', [], $deadline);
                $this->transactionDepth = 0;
                $this->savepoints = [];

                return;
            }

            $name = \end($this->savepoints);

            if (!\is_string($name)) {
                throw new ConnectionException('Transaction savepoint state is corrupted');
            }

            $this->sendQuery('ROLLBACK TO SAVEPOINT ' . $name, [], $deadline);
            $this->sendQuery('RELEASE SAVEPOINT ' . $name, [], $deadline);
            \array_pop($this->savepoints);
            $this->transactionDepth--;
        });
    }

    public function inTransaction(): bool
    {
        return $this->transactionDepth > 0;
    }

    public function lastInsertId(): ?string
    {
        return null;
    }

    public function isClosed(): bool
    {
        return $this->closed || !\is_resource($this->stream);
    }

    private function assertOpen(): void
    {
        if ($this->isClosed()) {
            throw new ConnectionException('Connection is closed');
        }
    }

    /**
     * @return resource
     */
    private function requireStream(): mixed
    {
        $stream = $this->stream;
        if (!\is_resource($stream)) {
            throw new ConnectionException('Connection is closed');
        }

        return $stream;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $stream = $this->stream;
        $this->stream = null;
        $this->buffer = '';
        $this->bufferOffset = 0;

        if (\is_resource($stream)) {
            @\fwrite($stream, Protocol::terminate());
            @\fclose($stream);
        }
    }

    public function getDriverName(): string
    {
        return 'pgsql';
    }

    private function startup(string $user, string $password, string $database, string $applicationName): void
    {
        $deadline = $this->deadline($this->requestTimeout);
        $this->writeAll(Protocol::startupMessage($user, $database, $applicationName), $deadline);
        $scram = null;

        while (true) {
            $message = $this->readMessage($deadline);
            $type = $message['type'];
            $payload = $message['payload'];

            switch ($type) {
                case 'R':
                    $auth = Protocol::parseAuthentication($payload);

                    switch ($auth['code']) {
                        case 0:
                            break;
                        case 3:
                            $this->writeAll(Protocol::password($password), $deadline);
                            break;
                        case 5:
                            if (\strlen($auth['data']) < 4) {
                                throw new ConnectionException('Malformed MD5 authentication request');
                            }

                            $salt = \substr($auth['data'], 0, 4);
                            $hash = 'md5' . \md5(\md5($password . $user) . $salt);
                            $this->writeAll(Protocol::password($hash), $deadline);
                            break;
                        case 10:
                            $mechanisms = \array_values(\array_filter(
                                \explode("\0", $auth['data']),
                                static fn(string $mechanism): bool => $mechanism !== '',
                            ));

                            if (!\in_array('SCRAM-SHA-256', $mechanisms, true)) {
                                throw new ConnectionException(
                                    'Unsupported SASL mechanisms: ' . \implode(', ', $mechanisms),
                                );
                            }

                            $scram = new Scram($user, $password);
                            $this->writeAll(
                                Protocol::saslInitialResponse('SCRAM-SHA-256', $scram->clientFirstMessage()),
                                $deadline,
                            );
                            break;
                        case 11:
                            if (!$scram instanceof Scram) {
                                throw new ConnectionException('Unexpected SCRAM continuation message');
                            }

                            $clientFinal = $scram->handleServerFirst($auth['data']);
                            $this->writeAll(Protocol::saslResponse($clientFinal), $deadline);
                            break;
                        case 12:
                            if (!$scram instanceof Scram) {
                                throw new ConnectionException('Unexpected SCRAM final message');
                            }

                            $scram->verifyServerFinal($auth['data']);
                            break;
                        default:
                            throw new ConnectionException(
                                'Unsupported PostgreSQL authentication method: ' . $auth['code'],
                            );
                    }

                    break;
                case 'S':
                    Protocol::parseParameterStatus($payload);

                    break;
                case 'K':
                    Protocol::parseBackendKeyData($payload);
                    break;
                case 'N':
                    break;
                case 'E':
                    throw ErrorMapper::fromFields(Protocol::parseErrorResponse($payload));
                case 'Z':
                    $this->transactionStatus = Protocol::parseReadyForQuery($payload);

                    return;
                default:
                    throw new ConnectionException('Unexpected PostgreSQL message type during startup: ' . $type);
            }
        }
    }

    private function runLocked(callable $callback): mixed
    {
        if (Coroutine::getCurrent() === null) {
            throw new \LogicException('PostgreSQL connection operations must be called inside a coroutine');
        }

        if ($this->isClosed()) {
            throw new ConnectionException('Connection is closed');
        }

        $this->mutex->lock();

        try {
            $this->assertOpen();

            return $callback();
        } finally {
            $this->mutex->unlock();
        }
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private function runDirect(string $sql, array $params): Result
    {
        if (Coroutine::getCurrent() === null) {
            throw new \LogicException('PostgreSQL connection operations must be called inside a coroutine');
        }

        if ($this->isClosed()) {
            throw new ConnectionException('Connection is closed');
        }

        $this->mutex->lock();

        try {
            $this->assertOpen();

            return $this->sendQuery($sql, $params, $this->deadline($this->requestTimeout));
        } finally {
            $this->mutex->unlock();
        }
    }

    /**
     * @param array<mixed> $params
     */
    private function sendQuery(string $sql, array $params, ?int $deadline): Result
    {
        if ($params === []) {
            $wire = Protocol::query($sql);
        } else {
            $compiled = SqlParameterCompiler::compile($sql, $params, true);
            $encoded = [];

            foreach ($compiled['params'] as $param) {
                $encoded[] = TypeCodec::encodeParam($param);
            }

            $wire = Protocol::parse($compiled['sql'])
                . Protocol::bind($encoded)
                . Protocol::describePortal()
                . Protocol::execute()
                . Protocol::sync();
        }

        $this->writeAll($wire, $deadline);

        $rows = [];
        $affectedRows = 0;
        $columns = [];
        $errorFields = null;
        $ready = false;

        while (!$ready) {
            $message = $this->readMessage($deadline);
            $type = $message['type'];
            $payload = $message['payload'];

            switch ($type) {
                case 'T':
                    $columns = Protocol::parseRowDescription($payload);
                    break;
                case 'D':
                    if ($columns === []) {
                        throw new ConnectionException('Received DataRow without RowDescription');
                    }

                    $values = Protocol::parseDataRow($payload);
                    $row = [];

                    foreach ($columns as $index => $column) {
                        $raw = $values[$index] ?? null;
                        $row[$column['name']] = $raw === null
                            ? null
                            : TypeCodec::decodeValue($column['typeOid'], $raw, $column['format']);
                    }

                    $rows[] = $row;
                    break;
                case 'C':
                    $affectedRows += TypeCodec::parseAffectedRows(Protocol::parseCommandComplete($payload));
                    break;
                case 'I':
                    break;
                case 'E':
                    if ($errorFields === null) {
                        $errorFields = Protocol::parseErrorResponse($payload);
                    }

                    break;
                case 'Z':
                    $this->transactionStatus = Protocol::parseReadyForQuery($payload);

                    if ($this->transactionStatus === 'I') {
                        $this->transactionDepth = 0;
                        $this->savepoints = [];
                    }

                    $ready = true;
                    break;
                case 'S':
                    Protocol::parseParameterStatus($payload);

                    break;
                case '1':
                case '2':
                case '3':
                case 'n':
                case 't':
                case 'N':
                case 'A':
                case 'K':
                    break;
                default:
                    $this->close();
                    throw new ConnectionException('Unexpected PostgreSQL message type: ' . $type);
            }
        }

        if ($errorFields !== null) {
            throw ErrorMapper::fromFields($errorFields, $sql);
        }

        return new Result($rows, $affectedRows);
    }

    /**
     * @return array{type: string, payload: string}
     */
    private function readMessage(?int $deadline): array
    {
        $header = $this->readExactly(5, $deadline);
        $parsed = Protocol::parseHeader($header);
        $length = $parsed['length'];

        if ($length > Protocol::MAX_MESSAGE_SIZE) {
            $this->close();
            throw new ConnectionException('PostgreSQL message exceeds maximum allowed size');
        }

        $payload = $length > 4 ? $this->readExactly($length - 4, $deadline) : '';

        return ['type' => $parsed['type'], 'payload' => $payload];
    }

    private function readExactly(int $length, ?int $deadline): string
    {
        if ($length === 0) {
            return '';
        }

        while (true) {
            $bufferLength = \strlen($this->buffer);
            $available = $bufferLength - $this->bufferOffset;

            if ($available >= $length) {
                if ($this->bufferOffset === 0 && $length === $bufferLength) {
                    $data = $this->buffer;
                    $this->buffer = '';
                    $this->bufferOffset = 0;

                    return $data;
                }

                $data = \substr($this->buffer, $this->bufferOffset, $length);
                $this->bufferOffset += $length;

                if ($this->bufferOffset >= $bufferLength) {
                    $this->buffer = '';
                    $this->bufferOffset = 0;
                }

                return $data;
            }

            if ($this->isClosed()) {
                throw new ConnectionException('Connection is closed');
            }

            $stream = $this->requireStream();
            $needed = $length - $available;
            $chunk = @\fread($stream, \max(8192, \min(65536, $needed)));

            if ($chunk === false) {
                $this->close();
                throw new ConnectionException('Failed to read from PostgreSQL connection');
            }

            if ($chunk !== '') {
                if ($this->bufferOffset >= $bufferLength) {
                    $this->buffer = $chunk;
                } elseif ($this->bufferOffset > 0) {
                    $this->buffer = \substr($this->buffer, $this->bufferOffset) . $chunk;
                } else {
                    $this->buffer .= $chunk;
                }

                $this->bufferOffset = 0;
                continue;
            }

            if (\feof($stream)) {
                $this->close();
                throw new ConnectionException('PostgreSQL connection closed by server');
            }

            try {
                Io::await(true, $stream, $deadline, 'PostgreSQL read timed out');
            } catch (\Throwable $error) {
                $this->close();

                if ($error instanceof ConnectionException) {
                    throw $error;
                }

                throw new ConnectionException('Failed to read from PostgreSQL connection: ' . $error->getMessage());
            }
        }
    }

    private function writeAll(string $data, ?int $deadline): void
    {
        $total = \strlen($data);
        $offset = 0;

        while ($offset < $total) {
            if ($this->isClosed()) {
                throw new ConnectionException('Connection is closed');
            }

            $stream = $this->requireStream();
            $chunk = $offset === 0 && $total <= 65536
                ? @\fwrite($stream, $data)
                : @\fwrite($stream, \substr($data, $offset, 65536));

            if ($chunk === false) {
                $this->close();
                throw new ConnectionException('Failed to write to PostgreSQL connection');
            }

            if ($chunk > 0) {
                $offset += $chunk;
                continue;
            }

            if (\feof($stream)) {
                $this->close();
                throw new ConnectionException('PostgreSQL connection closed by server while writing');
            }

            try {
                Io::await(false, $stream, $deadline, 'PostgreSQL write timed out');
            } catch (\Throwable $error) {
                $this->close();

                if ($error instanceof ConnectionException) {
                    throw $error;
                }

                throw new ConnectionException('Failed to write to PostgreSQL connection: ' . $error->getMessage());
            }
        }
    }

    private function deadline(float $seconds): ?int
    {
        if (!\is_finite($seconds) || $seconds <= 0.0) {
            return null;
        }

        return \hrtime(true) + (int) ($seconds * 1_000_000_000);
    }
}
