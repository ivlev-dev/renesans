<?php

declare(strict_types=1);

namespace Renesans\MongoDb;

use Renesans\EventLoop\EventLoop;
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

    /** @var list<Connection> */
    private array $idle = [];

    /** @var array<int, Connection> */
    private array $active = [];

    private int $nextRequestId = 0;

    private bool $connected = false;

    private bool $closed = false;

    public function __construct(?MongoClientOptions $options = null, ?EventLoop $loop = null)
    {
        $this->options = $options ?? new MongoClientOptions();
        unset($loop);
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

        $connections = $this->idle;
        $this->idle = [];

        foreach ($this->active as $connection) {
            $connections[] = $connection;
        }

        $this->active = [];

        foreach ($connections as $connection) {
            $connection->close();
        }
    }

    public function isConnected(): bool
    {
        return $this->connected && !$this->closed;
    }

    private function acquire(): Connection
    {
        while ($this->idle !== []) {
            $connection = \array_pop($this->idle);

            if (!$connection->isClosed()) {
                $this->active[\spl_object_id($connection)] = $connection;
                $this->connected = true;

                return $connection;
            }
        }

        if ($this->closed) {
            throw new ConnectionException('MongoDB client is closed');
        }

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

        $this->connected = true;
        $this->active[\spl_object_id($connection)] = $connection;

        return $connection;
    }

    private function release(Connection $connection, bool $healthy): void
    {
        unset($this->active[\spl_object_id($connection)]);

        if (!$healthy || $this->closed) {
            $connection->close();

            return;
        }

        if ($connection->isClosed()) {
            return;
        }

        $this->idle[] = $connection;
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

        $payload = $response['payload'] ?? null;

        if (!\is_string($payload) || $payload === '') {
            throw new ConnectionException('Invalid saslStart response: missing server-first payload');
        }

        $serverFirst = $payload;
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
        $payload = $response['payload'] ?? '';
        $verified = false;

        if (!\is_string($payload)) {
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

            $finalPayload = $response['payload'] ?? '';

            if (!\is_string($finalPayload)) {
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
