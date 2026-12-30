<?php

declare(strict_types=1);

namespace Renesans\MongoDb;

use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\Timer;
use Renesans\MongoDb\Bson\Binary;
use Renesans\MongoDb\Exception\CommandException;
use Renesans\MongoDb\Exception\ConnectionException;
use Renesans\MongoDb\Exception\MongoException;
use Renesans\MongoDb\Internal\Connection;
use Renesans\MongoDb\Internal\MessageCodec;
use Renesans\MongoDb\Internal\Scram;
use Renesans\MongoDb\Internal\TlsConfig;

final class MongoClient
{
    private const MAX_MESSAGE_SIZE = 67108864;

    private const MAX_REQUEST_ID = 2147483647;

    private readonly MongoClientOptions $options;

    private readonly MessageCodec $codec;

    private readonly EventLoop $loop;

    /** @var list<array{connection: Connection, lastUsed: float, createdAt: float}> */
    private array $idle = [];

    /** @var array<int, Connection> */
    private array $active = [];

    /** @var array<int, float> */
    private array $connectionCreatedAt = [];

    /** @var array<int, array{coroutine: Coroutine, timer: Timer}> */
    private array $waiters = [];

    private int $nextWaiterId = 0;

    private int $creating = 0;

    private int $nextRequestId = 0;

    private bool $connected = false;

    private bool $closed = false;

    public function __construct(?MongoClientOptions $options = null, ?EventLoop $loop = null)
    {
        $this->options = $options ?? new MongoClientOptions();
        $this->loop = $loop ?? (Coroutine::getCurrent()?->getLoop() ?? Loop::get());
        $this->codec = new MessageCodec();
    }

    public function getOptions(): MongoClientOptions
    {
        return $this->options;
    }

    public function selectDatabase(string $name): Database
    {
        return new Database($this, $name);
    }

    public function database(string $name): Database
    {
        return $this->selectDatabase($name);
    }

    public function selectCollection(string $database, string $collection): Collection
    {
        return $this->selectDatabase($database)->collection($collection);
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    public function command(string $database, array $command): array
    {
        if ($database === '') {
            throw new \InvalidArgumentException('MongoDB database name must not be empty');
        }

        if ($command === []) {
            throw new \InvalidArgumentException('MongoDB command must not be empty');
        }

        if ($this->closed) {
            throw new ConnectionException('MongoDB client is closed');
        }

        $connection = $this->acquire();

        try {
            $response = $this->sendCommand($connection, $database, $command);
        } catch (CommandException $error) {
            $this->release($connection, true);

            throw $error;
        } catch (\Throwable $error) {
            $this->release($connection, false);

            if ($error instanceof MongoException) {
                throw $error;
            }

            throw new ConnectionException('MongoDB command failed: ' . $error->getMessage(), 0, $error);
        }

        $this->release($connection, true);

        return $response;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->connected = false;
        $connections = [];

        foreach ($this->idle as $entry) {
            $connections[] = $entry['connection'];
        }

        $this->idle = [];

        foreach ($this->active as $connection) {
            $connections[] = $connection;
        }

        $this->active = [];
        $this->connectionCreatedAt = [];

        foreach ($connections as $connection) {
            $connection->close();
        }

        $waiters = $this->waiters;
        $this->waiters = [];

        foreach ($waiters as $waiter) {
            $waiter['timer']->cancel();
            $waiter['coroutine']->resumeWithError(new ConnectionException('MongoDB client is closed'));
        }
    }

    public function isConnected(): bool
    {
        return $this->connected && !$this->closed;
    }

    private function acquire(): Connection
    {
        $now = self::now();
        $this->pruneIdle($now);

        while ($this->idle !== []) {
            $entry = \array_pop($this->idle);
            $connection = $entry['connection'];

            if ($connection->isClosed() || $this->isExpired($entry, $now)) {
                $this->closeConnection($connection);
                continue;
            }

            $this->active[\spl_object_id($connection)] = $connection;
            $this->connected = true;

            return $connection;
        }

        if ($this->closed) {
            throw new ConnectionException('MongoDB client is closed');
        }

        $total = \count($this->active) + \count($this->idle) + $this->creating;

        if ($total < $this->options->maxConnections) {
            $this->creating++;

            try {
                $connection = Connection::connect(
                    $this->options->host,
                    $this->options->port,
                    \min($this->options->connectTimeout, $this->options->serverSelectionTimeout),
                    TlsConfig::fromOptions($this->options),
                );

                try {
                    if ($this->options->username !== '') {
                        $this->authenticate($connection);
                    }
                } catch (\Throwable $error) {
                    $connection->close();

                    if ($error instanceof ConnectionException) {
                        throw $error;
                    }

                    throw new ConnectionException('MongoDB authentication failed: ' . $error->getMessage(), 0, $error);
                }

                if ($this->closed) {
                    $connection->close();
                    throw new ConnectionException('MongoDB client is closed');
                }

                $this->connected = true;
                $this->connectionCreatedAt[\spl_object_id($connection)] = self::now();
                $this->active[\spl_object_id($connection)] = $connection;

                return $connection;
            } finally {
                $this->creating--;
            }
        }

        $coroutine = Coroutine::getCurrent();

        if ($coroutine === null) {
            throw new ConnectionException('MongoDB connection pool operations must be called inside a coroutine');
        }

        $connection = $this->waitForConnection($coroutine);

        if ($this->isClosed()) {
            unset($this->active[\spl_object_id($connection)]);
            $this->closeConnection($connection);
            throw new ConnectionException('MongoDB client is closed');
        }

        return $connection;
    }

    private function isClosed(): bool
    {
        return $this->closed;
    }

    private function release(Connection $connection, bool $healthy): void
    {
        $id = \spl_object_id($connection);
        unset($this->active[$id]);

        if (!$healthy || $this->closed || $connection->isClosed()) {
            $this->closeConnection($connection);

            return;
        }

        $now = self::now();
        $createdAt = $this->connectionCreatedAt[$id] ?? $now;

        if (
            $this->options->maxLifetime > 0.0
            && ($now - $createdAt) > $this->options->maxLifetime
        ) {
            $this->closeConnection($connection);

            return;
        }

        if ($this->waiters !== []) {
            $waiterId = \array_key_first($this->waiters);
            $waiter = $this->waiters[$waiterId];
            unset($this->waiters[$waiterId]);
            $waiter['timer']->cancel();
            $this->active[$id] = $connection;
            $waiter['coroutine']->resume($connection);

            return;
        }

        if ($this->options->maxIdle <= 0) {
            $this->closeConnection($connection);

            return;
        }

        while (\count($this->idle) >= $this->options->maxIdle) {
            $evicted = \array_shift($this->idle);
            $this->closeConnection($evicted['connection']);
        }

        $this->idle[] = [
            'connection' => $connection,
            'lastUsed' => $now,
            'createdAt' => $createdAt,
        ];
    }

    private function waitForConnection(Coroutine $coroutine): Connection
    {
        $id = ++$this->nextWaiterId;
        $timer = $this->loop->delay(
            $this->options->acquireTimeout,
            function () use ($id): void {
                $waiter = $this->waiters[$id] ?? null;

                if ($waiter === null) {
                    return;
                }

                unset($this->waiters[$id]);
                $waiter['coroutine']->resumeWithError(
                    new ConnectionException('Timed out waiting for a free MongoDB connection'),
                );
            },
        );

        $this->waiters[$id] = ['coroutine' => $coroutine, 'timer' => $timer];

        $onCancel = function () use ($id): void {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter === null) {
                return;
            }

            unset($this->waiters[$id]);
            $waiter['timer']->cancel();
        };

        try {
            $connection = Coroutine::suspend($onCancel);
        } finally {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->waiters[$id]);
                $waiter['timer']->cancel();
            }
        }

        if (!$connection instanceof Connection) {
            throw new ConnectionException('Invalid MongoDB connection received from pool');
        }

        return $connection;
    }

    /**
     * @param array{connection: Connection, lastUsed: float, createdAt: float} $entry
     */
    private function isExpired(array $entry, float $now): bool
    {
        if (
            $this->options->idleTimeout > 0.0
            && ($now - $entry['lastUsed']) > $this->options->idleTimeout
        ) {
            return true;
        }

        return $this->options->maxLifetime > 0.0
            && ($now - $entry['createdAt']) > $this->options->maxLifetime;
    }

    private function pruneIdle(float $now): void
    {
        if ($this->idle === []) {
            return;
        }

        $remaining = [];

        foreach ($this->idle as $entry) {
            if ($entry['connection']->isClosed() || $this->isExpired($entry, $now)) {
                $this->closeConnection($entry['connection']);
                continue;
            }

            $remaining[] = $entry;
        }

        $this->idle = $remaining;
    }

    private function closeConnection(Connection $connection): void
    {
        $id = \spl_object_id($connection);
        unset($this->connectionCreatedAt[$id]);

        if (!$connection->isClosed()) {
            $connection->close();
        }
    }

    private static function now(): float
    {
        return \hrtime(true) / 1_000_000_000;
    }

    private function authenticate(Connection $connection): void
    {
        $options = $this->options;
        $nonce = Scram::generateNonce();
        $clientFirstBare = Scram::clientFirstMessageBare($options->username, $nonce);
        $clientFirst = 'n,,' . $clientFirstBare;

        $response = $this->sendCommand($connection, $options->authSource, [
            'saslStart' => 1,
            'mechanism' => Scram::MECHANISM,
            'payload' => new Binary($clientFirst, 0),
        ]);

        $conversationId = $response['conversationId'] ?? null;

        if (!\is_int($conversationId)) {
            throw new ConnectionException('Invalid saslStart response: missing conversationId');
        }

        $serverFirst = self::decodeSaslPayload($response['payload'] ?? null);

        if ($serverFirst === null || $serverFirst === '') {
            throw new ConnectionException('Invalid saslStart response: missing server-first payload');
        }
        $parsed = Scram::parseServerFirstMessage($serverFirst);

        if (!\str_starts_with($parsed['nonce'], $nonce)) {
            throw new ConnectionException('SCRAM server nonce does not start with client nonce');
        }

        $clientFinalWithoutProof = Scram::clientFinalMessageWithoutProof($parsed['nonce']);
        $authMessage = $clientFirstBare . ',' . $serverFirst . ',' . $clientFinalWithoutProof;
        $proof = Scram::clientProof(
            $options->password,
            $parsed['salt'],
            $parsed['iterations'],
            $authMessage,
        );
        $clientFinal = $clientFinalWithoutProof . ',p=' . \base64_encode($proof);

        $response = $this->sendCommand($connection, $options->authSource, [
            'saslContinue' => 1,
            'conversationId' => $conversationId,
            'payload' => new Binary($clientFinal, 0),
        ]);

        $done = ($response['done'] ?? false) === true;
        $payload = self::decodeSaslPayload($response['payload'] ?? '');
        $verified = false;

        if ($payload === null) {
            throw new ConnectionException('Invalid saslContinue response: payload is not binary');
        }

        if ($payload !== '') {
            Scram::verifyServerFinalMessage(
                $payload,
                Scram::expectedServerSignature(
                    $options->password,
                    $parsed['salt'],
                    $parsed['iterations'],
                    $authMessage,
                ),
            );
            $verified = true;
        }

        if (!$done) {
            $response = $this->sendCommand($connection, $options->authSource, [
                'saslContinue' => 1,
                'conversationId' => $conversationId,
                'payload' => new Binary('', 0),
            ]);

            if (($response['done'] ?? false) !== true) {
                throw new ConnectionException('SCRAM authentication did not complete');
            }

            $finalPayload = self::decodeSaslPayload($response['payload'] ?? '');

            if ($finalPayload === null) {
                throw new ConnectionException('Invalid final saslContinue response payload');
            }

            if (!$verified) {
                if ($finalPayload === '') {
                    throw new ConnectionException('SCRAM server did not provide a verifier');
                }

                Scram::verifyServerFinalMessage(
                    $finalPayload,
                    Scram::expectedServerSignature(
                        $options->password,
                        $parsed['salt'],
                        $parsed['iterations'],
                        $authMessage,
                    ),
                );
            }
        } elseif (!$verified) {
            throw new ConnectionException('SCRAM server did not provide a verifier');
        }
    }

    private static function decodeSaslPayload(mixed $payload): ?string
    {
        if ($payload instanceof Binary) {
            return $payload->data;
        }

        return \is_string($payload) ? $payload : null;
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function sendCommand(Connection $connection, string $database, array $command): array
    {
        $deadline = \hrtime(true) + (int) ($this->options->requestTimeout * 1_000_000_000);

        if (!\array_key_exists('$db', $command)) {
            $command['$db'] = $database;
        }

        $this->nextRequestId++;

        if ($this->nextRequestId > self::MAX_REQUEST_ID || $this->nextRequestId <= 0) {
            $this->nextRequestId = 1;
        }

        $requestId = $this->nextRequestId;
        $message = $this->codec->encodeRequest($requestId, $command);
        $connection->writeAll($message, $deadline);

        $header = $connection->readExact(MessageCodec::HEADER_SIZE, $deadline);
        $parts = \unpack('Vlength/VrequestId/VresponseTo/VopCode', $header);

        if (!\is_array($parts)) {
            throw new ConnectionException('Failed to decode MongoDB response header');
        }

        $length = (int) ($parts['length'] ?? 0);

        if ($length < MessageCodec::HEADER_SIZE + 5 || $length > self::MAX_MESSAGE_SIZE) {
            throw new ConnectionException(\sprintf('Invalid MongoDB response length %d', $length));
        }

        $rest = $connection->readExact($length - MessageCodec::HEADER_SIZE, $deadline);
        $response = $this->codec->decodeResponseParts($header, $rest, $requestId);

        $ok = $response['ok'] ?? null;

        if ((! \is_int($ok) && !\is_float($ok)) || (float) $ok !== 1.0) {
            throw CommandException::fromResponse($response);
        }

        if (isset($response['writeErrors']) && \is_array($response['writeErrors']) && $response['writeErrors'] !== []) {
            $first = $response['writeErrors'][0] ?? [];

            if (!\is_array($first)) {
                $first = [];
            }

            throw CommandException::fromResponse($first);
        }

        if (isset($response['writeConcernError']) && \is_array($response['writeConcernError'])) {
            throw CommandException::fromResponse($response['writeConcernError']);
        }

        return $response;
    }
}
