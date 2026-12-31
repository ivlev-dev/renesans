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
use Renesans\Database\Postgres\Internal\StatementCache;
use Renesans\Database\Postgres\Internal\TypeCodec;
use Renesans\Database\Result;
use Renesans\EventLoop\EventLoop;

use function Renesans\Coroutine\streamIsEof;

final class PostgresConnection implements ConnectionInterface
{
    public const DEFAULT_STATEMENT_CACHE_SIZE = 128;

    /** @var resource|null */
    private mixed $stream;

    private bool $closed = false;

    private string $buffer = '';

    private int $bufferOffset = 0;

    private readonly Mutex $mutex;

    private int $transactionDepth = 0;

    private ?Coroutine $transactionOwner = null;

    private bool $transactionLockHeld = false;

    /** @var list<string> */
    private array $savepoints = [];

    private string $transactionStatus = 'I';

    private readonly StatementCache $statements;

    private int $nextStatementId = 1;

    /**
     * @param resource $stream
     */
    private function __construct(
        mixed $stream,
        EventLoop $loop,
        private readonly float $requestTimeout,
        int $statementCacheSize,
    ) {
        unset($loop);
        $this->stream = $stream;
        $this->mutex = new Mutex();
        $this->statements = new StatementCache($statementCacheSize);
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
        int $statementCacheSize = self::DEFAULT_STATEMENT_CACHE_SIZE,
    ): self {
        if (!\is_resource($stream)) {
            throw new ConnectionException('PostgreSQL stream must be a valid resource');
        }

        if ($statementCacheSize < 0) {
            throw new \InvalidArgumentException('Statement cache size must not be negative');
        }

        $connection = new self($stream, $loop, $requestTimeout, $statementCacheSize);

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
        $current = Coroutine::requireCurrent();
        $startDepth = $this->transactionDepth > 0 && $this->transactionOwner === $current
            ? $this->transactionDepth
            : 0;
        $this->beginTransaction();

        try {
            $result = $callback($this);
        } catch (\Throwable $error) {
            try {
                while ($this->transactionDepth > $startDepth && $this->transactionOwner === $current) {
                    $this->rollBack();
                }
            } catch (\Throwable $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }

            throw $error;
        }

        while ($this->transactionDepth > $startDepth && $this->transactionOwner === $current) {
            $this->commit();
        }

        return $result;
    }

    public function beginTransaction(): void
    {
        $current = Coroutine::requireCurrent();
        $this->assertOpen();

        if ($this->transactionDepth > 0 && $this->transactionOwner === $current) {
            $deadline = $this->deadline($this->requestTimeout);
            $name = 'sp_' . $this->transactionDepth;
            $this->sendQuery('SAVEPOINT ' . $name, [], $deadline);
            $this->savepoints[] = $name;
            $this->transactionDepth++;

            return;
        }

        $this->mutex->lock();

        try {
            $this->assertOpen();
            $deadline = $this->deadline($this->requestTimeout);
            $this->sendQuery('BEGIN', [], $deadline);
            $this->transactionDepth = 1;
            $this->savepoints = [];
            $this->transactionOwner = $current;
            $this->transactionLockHeld = true;
        } catch (\Throwable $error) {
            $this->transactionDepth = 0;
            $this->savepoints = [];
            $this->transactionOwner = null;

            if ($this->transactionLockHeld) {
                $this->transactionLockHeld = false;
            }

            try {
                $this->mutex->unlock();
            } catch (\Throwable $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }

            throw $error;
        }
    }

    public function commit(): void
    {
        $current = Coroutine::requireCurrent();
        $this->assertOpen();

        if ($this->transactionDepth === 0) {
            return;
        }

        if ($this->transactionOwner !== $current) {
            throw new ConnectionException('No active PostgreSQL transaction for the current coroutine');
        }

        try {
            $deadline = $this->deadline($this->requestTimeout);

            if ($this->transactionDepth === 1) {
                $this->sendQuery('COMMIT', [], $deadline);
                $this->transactionDepth = 0;
                $this->savepoints = [];
            } else {
                $name = \end($this->savepoints);

                if (!\is_string($name)) {
                    throw new ConnectionException('Transaction savepoint state is corrupted');
                }

                $this->sendQuery('RELEASE SAVEPOINT ' . $name, [], $deadline);
                \array_pop($this->savepoints);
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

    public function rollBack(): void
    {
        $current = Coroutine::requireCurrent();
        $this->assertOpen();

        if ($this->transactionDepth === 0) {
            return;
        }

        if ($this->transactionOwner !== $current) {
            throw new ConnectionException('No active PostgreSQL transaction for the current coroutine');
        }

        try {
            $deadline = $this->deadline($this->requestTimeout);

            if ($this->transactionDepth === 1) {
                $this->sendQuery('ROLLBACK', [], $deadline);
                $this->transactionDepth = 0;
                $this->savepoints = [];
            } else {
                $name = \end($this->savepoints);

                if (!\is_string($name)) {
                    throw new ConnectionException('Transaction savepoint state is corrupted');
                }

                $this->sendQuery('ROLLBACK TO SAVEPOINT ' . $name, [], $deadline);
                $this->sendQuery('RELEASE SAVEPOINT ' . $name, [], $deadline);
                \array_pop($this->savepoints);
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

    private function releaseTransactionLock(): void
    {
        $this->transactionDepth = 0;
        $this->savepoints = [];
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

    public function inTransaction(): bool
    {
        $current = Coroutine::getCurrent();

        if ($this->transactionDepth === 0) {
            return false;
        }

        return $current === null || $this->transactionOwner === $current;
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
        $this->releaseTransactionLock();
        $stream = $this->stream;
        $this->stream = null;
        $this->buffer = '';
        $this->bufferOffset = 0;
        $statementNames = $this->statements->values();
        $this->statements->clear();

        if (\is_resource($stream)) {
            $wire = '';

            foreach ($statementNames as $statementName) {
                $wire .= Protocol::closeStatement($statementName);
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $wire .= Protocol::terminate();
            @\fwrite($stream, $wire);
            \fclose($stream);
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
                                static fn (string $mechanism): bool => $mechanism !== '',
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

    /**
     * @param array<int|string, mixed> $params
     */
    private function runDirect(string $sql, array $params): Result
    {
        $current = Coroutine::getCurrent();

        if ($current === null) {
            throw new \LogicException('PostgreSQL connection operations must be called inside a coroutine');
        }

        if ($this->isClosed()) {
            throw new ConnectionException('Connection is closed');
        }

        $ownsLock = !($this->transactionDepth > 0 && $this->transactionOwner === $current);

        if ($ownsLock) {
            $this->mutex->lock();
        }

        try {
            $this->assertOpen();

            return $this->sendQuery($sql, $params, $this->deadline($this->requestTimeout));
        } finally {
            if ($ownsLock) {
                $this->mutex->unlock();
            }
        }
    }

    /**
     * @param array<mixed> $params
     */
    private function sendQuery(string $sql, array $params, ?int $deadline): Result
    {
        if ($params === []) {
            $this->writeAll(Protocol::query($sql), $deadline);
            $response = $this->readQueryResponse($deadline);

            if ($response['error'] !== null) {
                throw ErrorMapper::fromFields($response['error'], $sql);
            }

            return new Result($response['rows'], $response['affectedRows']);
        }

        $compiled = SqlParameterCompiler::compile($sql, $params, true, 'pgsql');
        $encoded = [];

        foreach ($compiled['params'] as $param) {
            $encoded[] = TypeCodec::encodeParam($param);
        }

        return $this->sendExtendedQuery($compiled['sql'], $encoded, $sql, $deadline);
    }

    /**
     * @param list<?string> $encoded
     */
    private function sendExtendedQuery(string $compiledSql, array $encoded, string $originalSql, ?int $deadline): Result
    {
        $attempt = 0;

        while (true) {
            [$wire, $statementName, $created, $reused] = $this->buildExtendedQuery($compiledSql, $encoded);
            $this->writeAll($wire, $deadline);
            $response = $this->readQueryResponse($deadline);

            if ($response['error'] === null) {
                return new Result($response['rows'], $response['affectedRows']);
            }

            if ($statementName !== null) {
                if ($created && !$response['parseCompleted']) {
                    $this->statements->remove($compiledSql);
                } elseif ($reused && self::isRetryableStatementError($response['error'])) {
                    $this->statements->remove($compiledSql);
                    $canRetry = $attempt === 0
                        && $this->transactionDepth === 0
                        && $this->transactionStatus === 'I';
                    $closed = $this->tryClosePreparedStatement($statementName, $deadline);

                    if ($canRetry && $closed) {
                        $attempt++;
                        continue;
                    }
                }
            }

            throw ErrorMapper::fromFields($response['error'], $originalSql);
        }
    }

    /**
     * @param list<?string> $encoded
     * @return array{0: string, 1: ?string, 2: bool, 3: bool}
     */
    private function buildExtendedQuery(string $compiledSql, array $encoded): array
    {
        $wire = '';
        $statementName = null;
        $created = false;
        $reused = false;

        if ($this->statements->capacity() > 0) {
            $statementName = $this->statements->get($compiledSql);

            if ($statementName !== null) {
                $reused = true;
            } else {
                $statementName = 'renesans_stmt_' . $this->nextStatementId;
                $this->nextStatementId++;
                $evicted = $this->statements->put($compiledSql, $statementName);

                if ($evicted !== null) {
                    $wire .= Protocol::closeStatement($evicted);
                }

                $wire .= Protocol::parse($compiledSql, $statementName);
                $created = true;
            }
        } else {
            $wire .= Protocol::parse($compiledSql);
        }

        $wire .= Protocol::bind($encoded, '', $statementName ?? '')
            . Protocol::describePortal()
            . Protocol::execute()
            . Protocol::sync();

        return [$wire, $statementName, $created, $reused];
    }

    /**
     * @param array<string, string> $fields
     */
    private static function isRetryableStatementError(array $fields): bool
    {
        $state = $fields['C'] ?? '';

        if ($state === '26000') {
            return true;
        }

        if ($state === '0A000') {
            $message = \strtolower($fields['M'] ?? '');

            return \str_contains($message, 'cached plan');
        }

        return false;
    }

    private function tryClosePreparedStatement(string $statementName, ?int $deadline): bool
    {
        try {
            $this->closePreparedStatement($statementName, $deadline);

            return true;
        } catch (\Throwable) {
            $this->close();

            return false;
        }
    }

    private function closePreparedStatement(string $statementName, ?int $deadline): void
    {
        $this->writeAll(Protocol::closeStatement($statementName) . Protocol::sync(), $deadline);

        while (true) {
            $message = $this->readMessage($deadline);
            $type = $message['type'];

            if ($type === 'Z') {
                $this->transactionStatus = Protocol::parseReadyForQuery($message['payload']);

                return;
            }

            if ($type === 'S') {
                Protocol::parseParameterStatus($message['payload']);
            }
        }
    }

    /**
     * @return array{rows: list<array<string, mixed>>, affectedRows: int, error: array<string, string>|null, parseCompleted: bool}
     */
    private function readQueryResponse(?int $deadline): array
    {
        $rows = [];
        $affectedRows = 0;
        $columns = [];
        $columnKeys = [];
        $errorFields = null;
        $parseCompleted = false;
        $ready = false;

        while (!$ready) {
            $message = $this->readMessage($deadline);
            $type = $message['type'];
            $payload = $message['payload'];

            switch ($type) {
                case 'T':
                    $columns = Protocol::parseRowDescription($payload);
                    $columnKeys = self::uniqueColumnKeys($columns);
                    break;
                case 'D':
                    if ($columns === []) {
                        throw new ConnectionException('Received DataRow without RowDescription');
                    }

                    $values = Protocol::parseDataRow($payload);
                    $row = [];

                    foreach ($columns as $index => $column) {
                        $raw = $values[$index] ?? null;
                        $row[$columnKeys[$index]] = $raw === null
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
                        if ($this->transactionDepth > 0) {
                            $this->releaseTransactionLock();
                        } else {
                            $this->transactionDepth = 0;
                            $this->savepoints = [];
                        }
                    }

                    $ready = true;
                    break;
                case 'S':
                    Protocol::parseParameterStatus($payload);

                    break;
                case '1':
                    $parseCompleted = true;
                    break;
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

        return [
            'rows' => $rows,
            'affectedRows' => $affectedRows,
            'error' => $errorFields,
            'parseCompleted' => $parseCompleted,
        ];
    }

    /**
     * @param list<array{name: string, typeOid: int, format: int}> $columns
     * @return list<string>
     */
    private static function uniqueColumnKeys(array $columns): array
    {
        $keys = [];
        $seen = [];

        foreach ($columns as $column) {
            $name = $column['name'];
            $key = $name;

            if (isset($seen[$key])) {
                $suffix = 2;

                do {
                    $key = $name . '__' . $suffix;
                    $suffix++;
                } while (isset($seen[$key]));
            }

            $seen[$key] = true;
            $keys[] = $key;
        }

        return $keys;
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
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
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

            if (streamIsEof($stream)) {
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
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
                ? @\fwrite($stream, $data)
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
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
