<?php

declare(strict_types=1);

namespace Renesans\Queue;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Exception\DeadlockException;
use Renesans\Queue\Exception\QueueDriverException;

use function Renesans\Coroutine\delay;

final class DatabaseQueueDriver implements QueueDriverInterface, FailedJobRetryInterface, QueueLeaseRenewalInterface
{
    private const int MAX_RESERVE_ATTEMPTS = 25;

    private readonly QueueOptions $options;

    private readonly QueueSchema $schema;

    private readonly JobSerializerInterface $serializer;

    private readonly string $driver;

    private readonly string $jobsTable;

    private readonly string $failedTable;

    private readonly string $insertSql;

    private readonly string $reserveSql;

    private readonly ?string $reserveSelectSql;

    private readonly bool $reserveReturning;

    private readonly string $selectByTokenSql;

    private readonly string $ackSql;

    private readonly string $deleteSql;

    private readonly string $deleteTokenSql;

    private readonly string $renewSql;

    private readonly string $releaseSql;

    private readonly string $failSelectSql;

    private readonly string $failInsertSql;

    private readonly string $failDeleteSql;

    private readonly string $sizeSql;

    private readonly string $clearSql;

    private readonly string $failedJobsSql;

    private readonly string $purgeFailedSql;

    private readonly string $retryFailedSelectSql;

    private readonly string $retryFailedSelectByIdSql;

    private readonly string $deleteFailedSql;

    private readonly string $existsSql;

    private readonly string $uniqueSelectSql;

    public function __construct(
        private readonly ConnectionInterface $connection,
        ?QueueOptions $options = null,
        string $tablePrefix = '',
        ?string $jobsTable = null,
        ?string $failedTable = null,
        ?JobSerializerInterface $serializer = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->options = $options ?? new QueueOptions();
        $this->schema = new QueueSchema($tablePrefix, $jobsTable, $failedTable);
        $this->serializer = $serializer ?? new DefaultJobSerializer();
        $this->driver = QueueSchema::normalizeDriver($connection->getDriverName());
        $this->jobsTable = QueueSchema::quoteIdentifier($this->schema->jobsTable(), $this->driver);
        $this->failedTable = QueueSchema::quoteIdentifier($this->schema->failedTable(), $this->driver);

        $driver = $this->driver;
        $quote = static fn (string $name): string => QueueSchema::quoteIdentifier($name, $driver);
        $cols = static function (array $names) use ($quote): string {
            $quoted = [];

            foreach ($names as $name) {
                $quoted[] = $quote($name);
            }

            return implode(', ', $quoted);
        };

        $id = $quote('id');
        $queue = $quote('queue');
        $jobClass = $quote('job_class');
        $payload = $quote('payload');
        $attempts = $quote('attempts');
        $maxAttempts = $quote('max_attempts');
        $availableAt = $quote('available_at');
        $reservedAt = $quote('reserved_at');
        $reservedUntil = $quote('reserved_until');
        $reservationToken = $quote('reservation_token');
        $timeout = $quote('timeout');
        $uniqueId = $quote('unique_id');
        $metadata = $quote('metadata');
        $createdAt = $quote('created_at');
        $failedAt = $quote('failed_at');

        $this->insertSql = 'INSERT INTO ' . $this->jobsTable . ' ('
            . $cols([
                'id',
                'queue',
                'job_class',
                'payload',
                'attempts',
                'max_attempts',
                'available_at',
                'reserved_at',
                'reserved_until',
                'reservation_token',
                'timeout',
                'unique_id',
                'metadata',
                'created_at',
                'failed_at',
            ])
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, ?, ?, ?, ?, NULL)';

        $reserveSet = 'UPDATE ' . $this->jobsTable . ' SET '
            . $reservedAt . ' = ?, '
            . $reservedUntil . ' = ?, '
            . $reservationToken . ' = ?, '
            . $attempts . ' = ' . $attempts . ' + 1';
        $reserveWhere = ' WHERE ' . $queue . ' = ?'
            . ' AND ' . $availableAt . ' <= ?'
            . ' AND (' . $reservedUntil . ' IS NULL OR ' . $reservedUntil . ' <= ?)'
            . ' ORDER BY ' . $availableAt . ' ASC, ' . $createdAt . ' ASC, ' . $id . ' ASC LIMIT 1';

        if ($driver === 'pgsql') {
            $this->reserveReturning = true;
            $this->reserveSelectSql = null;
            $this->reserveSql = $reserveSet
                . ' WHERE ' . $id . ' = (SELECT ' . $id . ' FROM ' . $this->jobsTable
                . $reserveWhere
                . ' FOR UPDATE SKIP LOCKED)'
                . ' AND (' . $reservedUntil . ' IS NULL OR ' . $reservedUntil . ' <= ?)'
                . ' RETURNING *';
        } elseif ($driver === 'sqlite') {
            $this->reserveReturning = false;
            $this->reserveSelectSql = null;
            $this->reserveSql = $reserveSet
                . ' WHERE ' . $id . ' = (SELECT ' . $id . ' FROM ' . $this->jobsTable
                . $reserveWhere . ')';
        } else {
            $this->reserveReturning = false;
            $lockClause = $driver === 'mysql' ? ' FOR UPDATE SKIP LOCKED' : '';
            $this->reserveSelectSql = 'SELECT * FROM ' . $this->jobsTable . $reserveWhere . $lockClause;
            $this->reserveSql = $reserveSet
                . ' WHERE ' . $id . ' = ?'
                . ' AND (' . $reservedUntil . ' IS NULL OR ' . $reservedUntil . ' <= ?)';
        }

        $this->selectByTokenSql = 'SELECT * FROM ' . $this->jobsTable
            . ' WHERE ' . $reservationToken . ' = ? LIMIT 1';

        $this->ackSql = 'DELETE FROM ' . $this->jobsTable
            . ' WHERE ' . $id . ' = ? AND ' . $reservationToken . ' = ?';

        $this->deleteSql = 'DELETE FROM ' . $this->jobsTable . ' WHERE ' . $id . ' = ?';

        $this->deleteTokenSql = 'DELETE FROM ' . $this->jobsTable
            . ' WHERE ' . $id . ' = ? AND ' . $reservationToken . ' = ?';

        $this->renewSql = 'UPDATE ' . $this->jobsTable . ' SET '
            . $reservedUntil . ' = ?'
            . ' WHERE ' . $id . ' = ? AND ' . $reservationToken . ' = ?';

        $this->releaseSql = 'UPDATE ' . $this->jobsTable . ' SET '
            . $reservedAt . ' = NULL, '
            . $reservedUntil . ' = NULL, '
            . $reservationToken . ' = NULL, '
            . $availableAt . ' = ?'
            . ' WHERE ' . $id . ' = ? AND ' . $reservationToken . ' = ?';

        $this->failSelectSql = 'SELECT * FROM ' . $this->jobsTable . ' WHERE ' . $id . ' = ? LIMIT 1';

        $this->failInsertSql = 'INSERT INTO ' . $this->failedTable . ' ('
            . $cols([
                'id',
                'queue',
                'job_class',
                'payload',
                'attempts',
                'max_attempts',
                'available_at',
                'created_at',
                'failed_at',
                'exception_class',
                'exception_message',
            ])
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

        $this->failDeleteSql = 'DELETE FROM ' . $this->jobsTable
            . ' WHERE ' . $id . ' = ? AND ' . $reservationToken . ' = ?';

        $this->sizeSql = 'SELECT COUNT(*) AS aggregate FROM ' . $this->jobsTable . ' WHERE ' . $queue . ' = ?';

        $this->clearSql = 'DELETE FROM ' . $this->jobsTable . ' WHERE ' . $queue . ' = ?';

        $this->failedJobsSql = 'SELECT * FROM ' . $this->failedTable
            . ' WHERE ' . $queue . ' = ?'
            . ' ORDER BY ' . $failedAt . ' ASC, ' . $id . ' ASC';

        $this->purgeFailedSql = 'DELETE FROM ' . $this->failedTable . ' WHERE ' . $queue . ' = ?';

        $this->retryFailedSelectSql = 'SELECT * FROM ' . $this->failedTable . ' WHERE ' . $queue . ' = ?';
        $this->retryFailedSelectByIdSql = $this->retryFailedSelectSql . ' AND ' . $id . ' = ?';
        $this->deleteFailedSql = 'DELETE FROM ' . $this->failedTable
            . ' WHERE ' . $queue . ' = ? AND ' . $id . ' = ?';

        $this->existsSql = 'SELECT ' . $id . ' FROM ' . $this->jobsTable . ' WHERE ' . $id . ' = ? LIMIT 1';
        $this->uniqueSelectSql = 'SELECT ' . $id . ' FROM ' . $this->jobsTable
            . ' WHERE ' . $queue . ' = ? AND ' . $uniqueId . ' = ? LIMIT 1';
    }

    public function push(QueueMessage $message): string
    {
        $stored = $message->reservationToken === null ? $message : $message->withReservationToken(null);
        $payload = $this->serializer->encodePayload($stored->payload);
        $metadata = $this->encodeMetadata($stored->metadata);
        $availableAt = $stored->availableAt <= 0
            ? ($stored->createdAt > 0 ? $stored->createdAt : time())
            : $stored->availableAt;
        $params = [
            $stored->id,
            $stored->queue,
            $stored->jobClass,
            $payload,
            $stored->attempts,
            $stored->maxAttempts,
            $availableAt,
            $stored->timeout,
            $stored->uniqueId,
            $metadata,
            $stored->createdAt,
        ];

        if ($stored->uniqueId !== null) {
            $existing = $this->connection->query($this->uniqueSelectSql, [$stored->queue, $stored->uniqueId])->first();

            if ($existing !== null) {
                return $this->requireString($existing['id'] ?? null, 'id');
            }
        }

        try {
            $this->connection->execute($this->insertSql, $params);
        } catch (\Throwable $error) {
            if ($stored->uniqueId !== null) {
                try {
                    $existing = $this->connection->query($this->uniqueSelectSql, [$stored->queue, $stored->uniqueId])->first();

                    if ($existing !== null) {
                        return $this->requireString($existing['id'] ?? null, 'id');
                    }
                } catch (\Throwable $lookupError) {
                    $this->logger?->warning('Queue unique job lookup failed after insert error', [
                        'queue' => $stored->queue,
                        'unique_id' => $stored->uniqueId,
                        'error_class' => $lookupError::class,
                        'error' => $lookupError->getMessage(),
                    ]);
                }
            }

            throw new QueueDriverException('Unable to push job to database queue: ' . $error->getMessage(), 0, $error);
        }

        return $stored->id;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function encodeMetadata(array $metadata): ?string
    {
        if ($metadata === []) {
            return null;
        }

        try {
            return json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException $error) {
            throw new QueueDriverException('Unable to encode database queue metadata: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * @return array<string, string>
     */
    private function decodeMetadata(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        if (!is_string($raw)) {
            throw new QueueDriverException('Database queue field "metadata" must be a JSON string');
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new QueueDriverException('Unable to decode database queue metadata: ' . $error->getMessage(), 0, $error);
        }

        if (!is_array($decoded)) {
            throw new QueueDriverException('Database queue field "metadata" must be a JSON object');
        }

        $metadata = [];

        foreach ($decoded as $key => $value) {
            if (!is_string($key) || $key === '' || !is_string($value)) {
                throw new QueueDriverException('Database queue metadata must map non-empty strings to strings');
            }

            $metadata[$key] = $value;
        }

        return $metadata;
    }

    public function reserve(string $queue, int $now, int $visibilityTimeout): ?ReservedJob
    {
        if (trim($queue) === '') {
            throw new InvalidArgumentException('Queue name must not be empty');
        }

        if ($visibilityTimeout < 1) {
            throw new InvalidArgumentException('Visibility timeout must be at least 1 second');
        }

        $until = $now + $visibilityTimeout;
        $token = bin2hex(random_bytes(16));

        for ($attempt = 0; $attempt < self::MAX_RESERVE_ATTEMPTS; $attempt++) {
            try {
                if ($this->reserveReturning) {
                    $row = $this->connection->query(
                        $this->reserveSql,
                        [$now, $until, $token, $queue, $now, $now, $now],
                    )->first();

                    if ($row === null) {
                        return null;
                    }

                    try {
                        $message = $this->messageFromRow($row);
                    } catch (QueueDriverException $error) {
                        $this->quarantineRow($row, $queue, $error, $now, $token);

                        continue;
                    }

                    return new ReservedJob($message, $token, $until, $message->attempts);
                }

                if ($this->reserveSelectSql !== null) {
                    $row = $this->connection->query(
                        $this->reserveSelectSql,
                        [$queue, $now, $now],
                    )->first();

                    if ($row === null) {
                        return null;
                    }

                    $id = $this->requireString($row['id'] ?? null, 'id');
                    $affected = $this->connection->execute(
                        $this->reserveSql,
                        [$now, $until, $token, $id, $now],
                    )->affectedRows();

                    if ($affected !== 1) {
                        continue;
                    }

                    try {
                        $stored = $this->messageFromRow($row);
                    } catch (QueueDriverException $error) {
                        $this->quarantineRow($row, $queue, $error, $now, $token);

                        continue;
                    }

                    $message = new QueueMessage(
                        id: $stored->id,
                        queue: $stored->queue,
                        jobClass: $stored->jobClass,
                        payload: $stored->payload,
                        attempts: $stored->attempts + 1,
                        maxAttempts: $stored->maxAttempts,
                        availableAt: $stored->availableAt,
                        createdAt: $stored->createdAt,
                        timeout: $stored->timeout,
                        uniqueId: $stored->uniqueId,
                        reservationToken: $token,
                        metadata: $stored->metadata,
                    );

                    return new ReservedJob($message, $token, $until, $message->attempts);
                }

                $affected = $this->connection->execute(
                    $this->reserveSql,
                    [$now, $until, $token, $queue, $now, $now],
                )->affectedRows();

                if ($affected !== 1) {
                    return null;
                }

                $row = $this->connection->query($this->selectByTokenSql, [$token])->first();

                if ($row === null) {
                    return null;
                }

                try {
                    $message = $this->messageFromRow($row);
                } catch (QueueDriverException $error) {
                    $this->quarantineRow($row, $queue, $error, $now, $token);

                    continue;
                }

                return new ReservedJob($message, $token, $until, $message->attempts);
            } catch (DeadlockException $error) {
                if ($attempt === self::MAX_RESERVE_ATTEMPTS - 1) {
                    throw new QueueDriverException('Unable to reserve job due to database lock contention', 0, $error);
                }

                $this->pause(0.01 * ($attempt + 1));

                continue;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function quarantineRow(
        array $row,
        string $queue,
        QueueDriverException $error,
        int $now,
        ?string $token = null,
    ): void {
        $id = is_string($row['id'] ?? null) && $row['id'] !== ''
            ? $row['id']
            : 'corrupt-' . hash('sha256', $queue . "\0" . $now . "\0" . $error->getMessage());
        $queueName = is_string($row['queue'] ?? null) && $row['queue'] !== '' ? $row['queue'] : $queue;
        $jobClass = is_string($row['job_class'] ?? null) && $row['job_class'] !== '' ? $row['job_class'] : 'unknown';
        $payload = '{}';
        $attemptsValue = $row['attempts'] ?? 0;
        $attempts = is_int($attemptsValue) || is_numeric($attemptsValue) ? (int) $attemptsValue : 0;
        $maxAttemptsValue = $row['max_attempts'] ?? 1;
        $maxAttempts = is_int($maxAttemptsValue) || is_numeric($maxAttemptsValue) ? max(1, (int) $maxAttemptsValue) : 1;
        $availableValue = $row['available_at'] ?? $now;
        $availableAt = is_int($availableValue) || is_numeric($availableValue) ? (int) $availableValue : $now;
        $createdValue = $row['created_at'] ?? $now;
        $createdAt = is_int($createdValue) || is_numeric($createdValue) ? (int) $createdValue : $now;

        try {
            $this->connection->transaction(function () use (
                $id,
                $queueName,
                $jobClass,
                $payload,
                $attempts,
                $maxAttempts,
                $availableAt,
                $createdAt,
                $now,
                $error,
                $token,
            ): void {
                $this->connection->execute($this->failInsertSql, [
                    $id,
                    $queueName,
                    $jobClass,
                    $payload,
                    $attempts,
                    $maxAttempts,
                    $availableAt,
                    $createdAt,
                    $now,
                    $error::class,
                    $error->getMessage(),
                ]);

                $deleted = $token !== null
                    ? $this->connection->execute($this->deleteTokenSql, [$id, $token])->affectedRows()
                    : $this->connection->execute($this->deleteSql, [$id])->affectedRows();

                if ($deleted !== 1) {
                    throw new QueueDriverException(sprintf(
                        'Corrupt database queue job "%s" changed during quarantine',
                        $id,
                    ));
                }
            });
        } catch (\Throwable $quarantineError) {
            $message = sprintf(
                'Unable to quarantine corrupt database queue job "%s": %s',
                $id,
                $quarantineError->getMessage(),
            );

            if ($this->logger !== null) {
                $this->logger->error('Queue corrupt job quarantine failed', [
                    'job_id' => $id,
                    'queue' => $queueName,
                    'job_class' => $jobClass,
                    'error_class' => $quarantineError::class,
                    'error' => $quarantineError->getMessage(),
                    'decode_error_class' => $error::class,
                    'decode_error' => $error->getMessage(),
                ]);
            } else {
                \error_log($message);
            }

            throw new QueueDriverException($message, 0, $quarantineError);
        }

        if ($this->logger !== null) {
            $this->logger->warning('Queue corrupt job quarantined', [
                'job_id' => $id,
                'queue' => $queueName,
                'job_class' => $jobClass,
                'decode_error_class' => $error::class,
                'decode_error' => $error->getMessage(),
            ]);
        } else {
            \error_log(sprintf(
                'Queue corrupt job quarantined: job "%s" in queue "%s": %s',
                $id,
                $queueName,
                $error->getMessage(),
            ));
        }
    }

    public function ack(QueueMessage $message): void
    {
        $token = $this->requireToken($message);

        try {
            $affected = $this->connection->execute($this->ackSql, [$message->id, $token])->affectedRows();
        } catch (\Throwable $error) {
            throw new QueueDriverException('Unable to acknowledge database queue job: ' . $error->getMessage(), 0, $error);
        }

        if ($affected === 0) {
            $this->assertMissingOrThrow($message->id, sprintf('Reservation token mismatch for job "%s"', $message->id));
        }
    }

    public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
    {
        if ($visibilityTimeout < 1) {
            throw new InvalidArgumentException('Visibility timeout must be at least 1 second');
        }

        $token = $this->requireToken($message);
        $until = $now + $visibilityTimeout;

        try {
            $affected = $this->connection->execute($this->renewSql, [$until, $message->id, $token])->affectedRows();

            if ($affected === 1) {
                return $until;
            }

            $row = $this->connection->query($this->selectByTokenSql, [$token])->first();
        } catch (\Throwable $error) {
            throw new QueueDriverException('Unable to renew database queue job: ' . $error->getMessage(), 0, $error);
        }

        if ($row === null || $this->nullableString($row['id'] ?? null, 'id') !== $message->id) {
            throw new QueueDriverException(sprintf(
                'Unable to renew job "%s": reservation is missing or token mismatch',
                $message->id,
            ));
        }

        return $until;
    }

    public function release(QueueMessage $message, int $delaySeconds, int $now): void
    {
        if ($delaySeconds < 0) {
            throw new InvalidArgumentException('Release delay must not be negative');
        }

        $token = $this->requireToken($message);

        try {
            $affected = $this->connection->execute($this->releaseSql, [$now + $delaySeconds, $message->id, $token])->affectedRows();
        } catch (\Throwable $error) {
            throw new QueueDriverException('Unable to release database queue job: ' . $error->getMessage(), 0, $error);
        }

        if ($affected !== 1) {
            throw new QueueDriverException(sprintf(
                'Unable to release job "%s": reservation is missing or token mismatch',
                $message->id,
            ));
        }
    }

    public function fail(
        QueueMessage $message,
        int $now,
        ?string $errorClass = null,
        ?string $errorMessage = null,
    ): void {
        $token = $this->requireToken($message);

        try {
            $this->connection->transaction(function () use (
                $message,
                $token,
                $now,
                $errorClass,
                $errorMessage,
            ): void {
                $row = $this->connection->query($this->failSelectSql, [$message->id])->first();

                if ($row === null) {
                    throw new QueueDriverException(sprintf('Job "%s" does not exist in the queue', $message->id));
                }

                $currentToken = $this->nullableString($row['reservation_token'] ?? null, 'reservation_token');

                if ($currentToken === null || $currentToken !== $token) {
                    throw new QueueDriverException(sprintf('Reservation token mismatch for job "%s"', $message->id));
                }

                $storedMessage = $this->messageFromRow($row);
                $failedJob = FailedJob::fromMessage($storedMessage, $now, $errorClass, $errorMessage);
                $payload = $this->serializer->encodePayload($failedJob->payload);

                $this->connection->execute($this->failInsertSql, [
                    $storedMessage->id,
                    $storedMessage->queue,
                    $storedMessage->jobClass,
                    $payload,
                    $storedMessage->attempts,
                    $storedMessage->maxAttempts,
                    $storedMessage->availableAt,
                    $storedMessage->createdAt,
                    $now,
                    $errorClass,
                    $errorMessage,
                ]);

                $deleted = $this->connection->execute($this->failDeleteSql, [$message->id, $token])->affectedRows();

                if ($deleted !== 1) {
                    throw new QueueDriverException(sprintf('Reservation token mismatch for job "%s"', $message->id));
                }
            });
        } catch (QueueDriverException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new QueueDriverException('Unable to move database queue job to failed storage: ' . $error->getMessage(), 0, $error);
        }
    }

    public function delete(QueueMessage $message): void
    {
        if ($message->reservationToken === null) {
            $this->connection->execute($this->deleteSql, [$message->id]);

            return;
        }

        $affected = $this->connection->execute($this->deleteTokenSql, [$message->id, $message->reservationToken])->affectedRows();

        if ($affected === 0) {
            $this->assertMissingOrThrow($message->id, sprintf('Reservation token mismatch for job "%s"', $message->id));
        }
    }

    public function size(string $queue): int
    {
        $row = $this->connection->query($this->sizeSql, [$queue])->first();

        if ($row === null) {
            return 0;
        }

        return $this->requireInt($row['aggregate'] ?? 0, 'aggregate');
    }

    public function clear(string $queue): void
    {
        $this->connection->execute($this->clearSql, [$queue]);
    }

    public function failedJobs(string $queue, ?int $limit = null): array
    {
        if ($limit !== null && $limit < 0) {
            throw new InvalidArgumentException('Limit must not be negative');
        }

        if ($limit === 0) {
            return [];
        }

        $original = $this->options->originalQueue($queue);
        $sql = $limit === null ? $this->failedJobsSql : $this->failedJobsSql . ' LIMIT ' . $limit;
        $rows = $this->connection->query($sql, [$original])->rows();
        $jobs = [];

        foreach ($rows as $row) {
            $jobs[] = $this->failedJobFromRow($row);
        }

        return $jobs;
    }

    public function purgeFailed(string $queue): int
    {
        $original = $this->options->originalQueue($queue);

        return $this->connection->execute($this->purgeFailedSql, [$original])->affectedRows();
    }

    public function retryFailed(string $queue, ?string $id = null): int
    {
        if ($id !== null && trim($id) === '') {
            throw new InvalidArgumentException('Failed job id must not be empty');
        }

        $original = $this->options->originalQueue($queue);

        try {
            return $this->connection->transaction(function () use ($original, $id): int {
                $sql = $id === null ? $this->retryFailedSelectSql : $this->retryFailedSelectByIdSql;
                $params = $id === null ? [$original] : [$original, $id];
                $rows = $this->connection->query($sql, $params)->rows();
                $retried = 0;

                foreach ($rows as $row) {
                    $failedJob = $this->failedJobFromRow($row);
                    $targetQueue = $this->options->originalQueue($failedJob->queue);
                    $payload = $this->serializer->encodePayload($failedJob->payload);
                    $availableAt = $failedJob->failedAt > 0 ? $failedJob->failedAt : time();

                    $this->connection->execute($this->insertSql, [
                        $failedJob->id,
                        $targetQueue,
                        $failedJob->jobClass,
                        $payload,
                        0,
                        $failedJob->maxAttempts,
                        $availableAt,
                        null,
                        null,
                        null,
                        $failedJob->createdAt > 0 ? $failedJob->createdAt : $availableAt,
                    ]);

                    $deleted = $this->connection->execute($this->deleteFailedSql, [$original, $failedJob->id])->affectedRows();

                    if ($deleted !== 1) {
                        throw new QueueDriverException(sprintf(
                            'Unable to remove failed database queue job "%s" during retry',
                            $failedJob->id,
                        ));
                    }

                    $retried++;
                }

                return $retried;
            });
        } catch (QueueDriverException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new QueueDriverException('Unable to retry failed database queue jobs: ' . $error->getMessage(), 0, $error);
        }
    }

    public function schema(): QueueSchema
    {
        return $this->schema;
    }

    public function connection(): ConnectionInterface
    {
        return $this->connection;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function messageFromRow(array $row): QueueMessage
    {
        $payloadRaw = $this->requireString($row['payload'] ?? null, 'payload');

        try {
            $payload = $this->serializer->decodePayload($payloadRaw);
        } catch (\Throwable $error) {
            throw new QueueDriverException('Unable to decode database queue payload: ' . $error->getMessage(), 0, $error);
        }

        $metadata = $this->decodeMetadata($row['metadata'] ?? null);

        try {
            return new QueueMessage(
                id: $this->requireString($row['id'] ?? null, 'id'),
                queue: $this->requireString($row['queue'] ?? null, 'queue'),
                jobClass: $this->requireString($row['job_class'] ?? null, 'job_class'),
                payload: $payload,
                attempts: $this->requireInt($row['attempts'] ?? 0, 'attempts'),
                maxAttempts: $this->requireInt($row['max_attempts'] ?? 1, 'max_attempts'),
                availableAt: $this->requireInt($row['available_at'] ?? 0, 'available_at'),
                createdAt: $this->requireInt($row['created_at'] ?? 0, 'created_at'),
                timeout: $this->nullableFloat($row['timeout'] ?? null, 'timeout'),
                uniqueId: $this->nullableString($row['unique_id'] ?? null, 'unique_id'),
                reservationToken: $this->nullableString($row['reservation_token'] ?? null, 'reservation_token'),
                metadata: $metadata,
            );
        } catch (QueueDriverException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new QueueDriverException('Invalid database queue message: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function failedJobFromRow(array $row): FailedJob
    {
        $payloadRaw = $this->requireString($row['payload'] ?? null, 'payload');

        try {
            $payload = $this->serializer->decodePayload($payloadRaw);
        } catch (\Throwable $error) {
            throw new QueueDriverException('Unable to decode failed job payload: ' . $error->getMessage(), 0, $error);
        }

        return new FailedJob(
            id: $this->requireString($row['id'] ?? null, 'id'),
            queue: $this->requireString($row['queue'] ?? null, 'queue'),
            jobClass: $this->requireString($row['job_class'] ?? null, 'job_class'),
            payload: $payload,
            attempts: $this->requireInt($row['attempts'] ?? 0, 'attempts'),
            maxAttempts: $this->requireInt($row['max_attempts'] ?? 1, 'max_attempts'),
            failedAt: $this->requireInt($row['failed_at'] ?? 0, 'failed_at'),
            exceptionClass: $this->nullableString($row['exception_class'] ?? null, 'exception_class'),
            exceptionMessage: $this->nullableString($row['exception_message'] ?? null, 'exception_message'),
            createdAt: $this->requireInt($row['created_at'] ?? 0, 'created_at'),
        );
    }

    private function assertMissingOrThrow(string $id, string $message): void
    {
        $row = $this->connection->query($this->existsSql, [$id])->first();

        if ($row !== null) {
            throw new QueueDriverException($message);
        }
    }

    private function requireToken(QueueMessage $message): string
    {
        if ($message->reservationToken === null || $message->reservationToken === '') {
            throw new QueueDriverException(sprintf('Job "%s" does not have a reservation token', $message->id));
        }

        return $message->reservationToken;
    }

    private function pause(float $seconds): void
    {
        if (Coroutine::getCurrent() !== null) {
            delay($seconds);

            return;
        }

        usleep((int) ($seconds * 1_000_000));
    }

    private function requireString(mixed $value, string $field): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new QueueDriverException(sprintf('Database queue field "%s" must be a string', $field));
    }

    private function requireInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new QueueDriverException(sprintf('Database queue field "%s" must be an integer', $field));
    }

    private function nullableString(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->requireString($value, $field);
    }

    private function nullableFloat(mixed $value, string $field): ?float
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        throw new QueueDriverException(sprintf('Database queue field "%s" must be numeric or null', $field));
    }
}
