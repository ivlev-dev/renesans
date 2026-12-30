<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Mutex;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Mysql\Internal\Auth;
use Renesans\Database\Mysql\Internal\ColumnDefinition;
use Renesans\Database\Mysql\Internal\ErrorMapper;
use Renesans\Database\Mysql\Internal\Handshake;
use Renesans\Database\Mysql\Internal\PacketCodec;
use Renesans\Database\Mysql\Internal\PacketStream;
use Renesans\Database\Mysql\Internal\Protocol;
use Renesans\Database\Mysql\Internal\ProtocolException;
use Renesans\Database\Mysql\Internal\ResultDecoder;
use Renesans\Database\Mysql\Internal\StatementCache;
use Renesans\Database\Mysql\Internal\TlsConfig;
use Renesans\Database\Mysql\Internal\ValueEncoder;
use Renesans\Database\Result;
use Renesans\Database\Internal\SqlParameterCompiler;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

final class MysqlConnection implements ConnectionInterface
{
    public const DEFAULT_STATEMENT_CACHE_SIZE = 128;

    private const DEFAULT_PORT = 3306;

    private bool $closed = false;

    private bool $deprecateEof = false;

    private int $capabilities = 0;

    private int $transactionDepth = 0;

    private ?Coroutine $transactionOwner = null;

    private bool $transactionLockHeld = false;

    private bool $allowPublicKeyRetrieval = false;

    private ?string $lastInsertId = null;

    private readonly Mutex $mutex;

    private readonly StatementCache $statements;

    private function __construct(
        private readonly PacketStream $stream,
        EventLoop $loop,
        private readonly float $requestTimeout,
        int $statementCacheSize,
    ) {
        unset($loop);
        $this->mutex = new Mutex();
        $this->statements = new StatementCache($statementCacheSize);
    }

    public static function connect(ConnectionOptions $options, ?EventLoop $loop = null): self
    {
        $loop ??= Coroutine::getCurrent()?->getLoop() ?? Loop::get();
        $host = self::resolveHost($options);
        $port = $options->port > 0 ? $options->port : self::DEFAULT_PORT;
        $socket = $options->getOption('socket');
        $address = is_string($socket) && $socket !== ''
            ? 'unix://' . $socket
            : 'tcp://' . $host . ':' . $port;
        $connectTimeout = self::parseTimeout($options->getOption('connect_timeout', 5.0), 'connect_timeout', 5.0);
        $requestTimeout = self::parseTimeout($options->getOption('request_timeout', 30.0), 'request_timeout', 30.0);

        $username = $options->username !== ''
            ? $options->username
            : (string) $options->getOption('user', '');
        $password = $options->password;
        $database = $options->database;
        $charsetId = self::charsetId((string) $options->getOption('charset', 'utf8mb4'));
        $isUnixSocket = is_string($socket) && $socket !== '';
        $tls = TlsConfig::fromOptions($options, $isUnixSocket ? 'localhost' : $host);
        $statementCacheSize = self::parseStatementCacheSize(
            $options->getOption('statement_cache_size', self::DEFAULT_STATEMENT_CACHE_SIZE),
        );
        $stream = PacketStream::connect($address, $connectTimeout, $loop, $tls);

        try {
            $connection = new self($stream, $loop, $requestTimeout, $statementCacheSize);
            $connection->allowPublicKeyRetrieval = self::parseBoolOption(
                $options->getOption('allow_public_key_retrieval', $options->getOption('allowPublicKeyRetrieval', false)),
                'allow_public_key_retrieval',
            );
            $connection->authenticate(
                $username,
                $password,
                $database,
                $charsetId,
                $connectTimeout,
                $tls,
            );
        } catch (ProtocolException $error) {
            $stream->close();
            throw new ConnectionException('MySQL protocol error: ' . $error->getMessage());
        } catch (\Throwable $error) {
            $stream->close();
            throw $error;
        }

        return $connection;
    }

    public function query(string $sql, array $params = []): Result
    {
        return $this->run($sql, $params);
    }

    public function execute(string $sql, array $params = []): Result
    {
        return $this->run($sql, $params);
    }

    public function transaction(callable $callback): mixed
    {
        $current = Coroutine::requireCurrent();
        $depthBefore = $this->transactionDepth > 0 && $this->transactionOwner === $current
            ? $this->transactionDepth
            : 0;
        $this->beginTransaction();

        try {
            $result = $callback($this);

            while ($this->transactionDepth > $depthBefore && $this->transactionOwner === $current) {
                $this->commit();
            }

            return $result;
        } catch (\Throwable $error) {
            while ($this->transactionDepth > $depthBefore && $this->transactionOwner === $current) {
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
        $current = Coroutine::requireCurrent();
        $this->assertOpen();

        if ($this->transactionDepth > 0 && $this->transactionOwner === $current) {
            $depth = $this->transactionDepth;
            $this->run('SAVEPOINT sp_' . $depth, []);
            $this->transactionDepth = $depth + 1;

            return;
        }

        $this->mutex->lock();

        try {
            $this->assertOpen();
            $this->transactionDepth = 1;
            $this->transactionOwner = $current;
            $this->transactionLockHeld = true;
            $this->run('BEGIN', []);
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
        $current = Coroutine::requireCurrent();
        $this->assertOpen();

        if ($this->transactionDepth === 0) {
            throw new QueryException('No active transaction to commit');
        }

        if ($this->transactionOwner !== $current) {
            throw new QueryException('No active MySQL transaction for the current coroutine');
        }

        try {
            if ($this->transactionDepth === 1) {
                $this->run('COMMIT', []);
                $this->transactionDepth = 0;
            } else {
                $savepoint = 'sp_' . ($this->transactionDepth - 1);
                $this->run('RELEASE SAVEPOINT ' . $savepoint, []);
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
            throw new QueryException('No active transaction to roll back');
        }

        if ($this->transactionOwner !== $current) {
            throw new QueryException('No active MySQL transaction for the current coroutine');
        }

        try {
            if ($this->transactionDepth === 1) {
                $this->run('ROLLBACK', []);
                $this->transactionDepth = 0;
            } else {
                $savepoint = 'sp_' . ($this->transactionDepth - 1);
                $this->run('ROLLBACK TO SAVEPOINT ' . $savepoint, []);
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
        return $this->closed || $this->stream->isClosed();
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $statementIds = $this->statements->values();
        $this->statements->clear();

        if (!$this->stream->isClosed()) {
            try {
                foreach ($statementIds as $statementId) {
                    $sequence = 0;
                    $this->stream->writePacket(
                        chr(Protocol::COM_STMT_CLOSE) . pack('V', $statementId),
                        $sequence,
                        null,
                    );
                }

                $sequence = 0;
                $this->stream->writePacket(chr(Protocol::COM_QUIT), $sequence, null);
            } catch (\Throwable) {
                // Best-effort COM_QUIT on close; ignore transport failures.
            }
        }

        $this->releaseTransactionLock();
        $this->stream->close();
    }

    public function getDriverName(): string
    {
        return 'mysql';
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private function run(string $sql, array $params): Result
    {
        $this->assertOpen();
        $current = Coroutine::requireCurrent();
        unset($current);

        $ownsLock = $this->ownsTransactionLock();

        if (!$ownsLock) {
            $this->mutex->lock();
        }

        try {
            $this->assertOpen();
            $compiledSql = $sql;
            $compiledParams = [];

            if ($params !== []) {
                $compiled = SqlParameterCompiler::compile($sql, $params, false, 'mysql');
                $compiledSql = $compiled['sql'];
                $compiledParams = $compiled['params'];
            }

            $deadline = hrtime(true) + (int) ($this->requestTimeout * 1_000_000_000);

            if ($compiledParams === []) {
                $sequence = 0;
                $this->stream->writePacket(
                    chr(Protocol::COM_QUERY) . $compiledSql,
                    $sequence,
                    $deadline,
                );

                return $this->readCommandResponse($compiledSql, false, $deadline, $sequence);
            }

            return $this->runPrepared($compiledSql, $compiledParams, $deadline);
        } catch (ProtocolException $error) {
            $this->markBroken();
            throw new QueryException('MySQL protocol error: ' . $error->getMessage(), $sql, $error);
        } catch (ConnectionException $error) {
            $this->markBroken();
            throw $error;
        } finally {
            if (!$ownsLock && $this->mutex->isLocked()) {
                $this->mutex->unlock();
            }
        }
    }

    /**
     * @param list<mixed> $params
     */
    private function runPrepared(string $sql, array $params, ?int $deadline): Result
    {
        $statementId = $this->prepareStatement($sql, $deadline);
        $cached = $this->statements->capacity() > 0;

        try {
            $encoded = ValueEncoder::encodeParams($params);
            $payload = chr(Protocol::COM_STMT_EXECUTE)
                . pack('V', $statementId)
                . "\x00"
                . pack('V', 1)
                . $encoded['nullBitmap']
                . "\x01"
                . $encoded['types']
                . $encoded['values'];
            $sequence = 0;
            $this->stream->writePacket($payload, $sequence, $deadline);
            $result = $this->readCommandResponse($sql, true, $deadline, $sequence);

            if (!$cached) {
                $this->closeStatement($statementId, $deadline);
            }

            return $result;
        } catch (ProtocolException $error) {
            $this->markBroken();
            throw $error;
        } catch (\Throwable $error) {
            if ($cached) {
                if ($this->statements->removeIf($sql, $statementId)) {
                    $this->closeStatementBestEffort($statementId, $deadline);
                }
            } else {
                $this->closeStatementBestEffort($statementId, $deadline);
            }

            throw $error;
        }
    }

    private function prepareStatement(string $sql, ?int $deadline): int
    {
        $cached = $this->statements->get($sql);

        if ($cached !== null) {
            return $cached;
        }

        $sequence = 0;
        $this->stream->writePacket(
            chr(Protocol::COM_STMT_PREPARE) . $sql,
            $sequence,
            $deadline,
        );
        $packet = $this->stream->readPacket($deadline, 'MySQL read timed out', $sequence);
        $expectedSequence = ($packet['sequence'] + 1) & 0xFF;
        $payload = $packet['payload'];

        if ($payload === '') {
            throw new ProtocolException('Empty COM_STMT_PREPARE response');
        }

        if (ord($payload[0]) === Protocol::AUTH_ERR) {
            throw ErrorMapper::mapPacket($payload, $sql);
        }

        if (ord($payload[0]) !== 0x00) {
            throw new ProtocolException('Unexpected COM_STMT_PREPARE response');
        }

        $offset = 1;

        if (strlen($payload) < 12) {
            throw new ProtocolException('Truncated COM_STMT_PREPARE response');
        }

        $statementId = PacketCodec::readUnsignedInt($payload, $offset);
        $numColumns = PacketCodec::readUnsignedShort($payload, $offset);
        $numParams = PacketCodec::readUnsignedShort($payload, $offset);

        if ($numParams > 0) {
            $this->readColumnDefinitions($numParams, $deadline, $sql, $expectedSequence);
        }

        if ($numColumns > 0) {
            $this->readColumnDefinitions($numColumns, $deadline, $sql, $expectedSequence);
        }

        $evicted = $this->statements->put($sql, $statementId);

        if ($evicted !== null) {
            $this->closeStatement($evicted, $deadline);
        }

        return $statementId;
    }

    private function closeStatement(int $statementId, ?int $deadline): void
    {
        $sequence = 0;
        $this->stream->writePacket(
            chr(Protocol::COM_STMT_CLOSE) . pack('V', $statementId),
            $sequence,
            $deadline,
        );
    }

    private function closeStatementBestEffort(int $statementId, ?int $deadline): void
    {
        if ($this->stream->isClosed()) {
            return;
        }

        try {
            $this->closeStatement($statementId, $deadline);
        } catch (\Throwable) {
            // Best-effort statement cleanup in finally; do not mask the primary error.
        }
    }

    private function readCommandResponse(string $sql, bool $binary, ?int $deadline, int $expectedSequence): Result
    {
        $packet = $this->stream->readPacket($deadline, 'MySQL read timed out', $expectedSequence);
        $expectedSequence = ($packet['sequence'] + 1) & 0xFF;
        $payload = $packet['payload'];

        if ($payload === '') {
            throw new ProtocolException('Empty MySQL command response');
        }

        $header = ord($payload[0]);

        if ($header === Protocol::AUTH_ERR) {
            throw ErrorMapper::mapPacket($payload, $sql);
        }

        if ($header === 0x00) {
            $ok = Handshake::parseOkPacket($payload);
            $this->lastInsertId = (string) $ok['lastInsertId'];

            return new Result([], $ok['affectedRows'], $this->lastInsertId);
        }

        $offset = 0;
        $columnCount = PacketCodec::readLenencInt($payload, $offset);

        if ($columnCount <= 0) {
            throw new ProtocolException('Invalid MySQL resultset column count');
        }

        $columns = $this->readColumnDefinitions($columnCount, $deadline, $sql, $expectedSequence);
        $columnKeys = self::uniqueColumnKeys($columns);
        $rows = [];

        while (true) {
            $rowPacket = $this->stream->readPacket($deadline, 'MySQL read timed out', $expectedSequence);
            $expectedSequence = ($rowPacket['sequence'] + 1) & 0xFF;
            $rowPayload = $rowPacket['payload'];

            if ($rowPayload === '') {
                throw new ProtocolException('Empty MySQL resultset packet');
            }

            if ($this->isResultTerminator($rowPayload)) {
                break;
            }

            $rows[] = $binary
                ? ResultDecoder::decodeBinaryRow($rowPayload, $columns, $columnKeys)
                : ResultDecoder::decodeTextRow($rowPayload, $columns, $columnKeys);
        }

        return new Result($rows, 0, null);
    }

    /**
     * @return list<ColumnDefinition>
     */
    /**
     * @return list<ColumnDefinition>
     */
    private function readColumnDefinitions(int $count, ?int $deadline, string $sql, int &$expectedSequence): array
    {
        $columns = [];

        for ($i = 0; $i < $count; $i++) {
            $packet = $this->stream->readPacket($deadline, 'MySQL read timed out', $expectedSequence);
            $expectedSequence = ($packet['sequence'] + 1) & 0xFF;
            $payload = $packet['payload'];

            if ($payload === '') {
                throw new ProtocolException('Empty MySQL column definition packet');
            }

            if (ord($payload[0]) === Protocol::AUTH_ERR) {
                throw ErrorMapper::mapPacket($payload, $sql);
            }

            $columns[] = ColumnDefinition::parse($payload);
        }

        if (!$this->deprecateEof) {
            $terminator = $this->stream->readPacket($deadline, 'MySQL read timed out', $expectedSequence);
            $expectedSequence = ($terminator['sequence'] + 1) & 0xFF;

            if ($terminator['payload'] === '') {
                throw new ProtocolException('Empty MySQL column definition terminator');
            }
        }

        return $columns;
    }

    private function isResultTerminator(string $payload): bool
    {
        $first = ord($payload[0]);

        if ($first !== 0xFE) {
            return false;
        }

        if (strlen($payload) < 9) {
            return true;
        }

        return $this->deprecateEof && $this->isOkTerminatorPayload($payload);
    }

    private function isOkTerminatorPayload(string $payload): bool
    {
        $offset = 1;

        try {
            PacketCodec::readLenencInt($payload, $offset);
            PacketCodec::readLenencInt($payload, $offset);
        } catch (ProtocolException) {
            return false;
        }

        if ($offset + 4 > strlen($payload)) {
            return false;
        }

        $offset += 4;

        if ($offset === strlen($payload)) {
            return true;
        }

        try {
            PacketCodec::readLenencString($payload, $offset);
        } catch (ProtocolException) {
            return false;
        }

        return $offset === strlen($payload);
    }

    /**
     * @param list<ColumnDefinition> $columns
     * @return list<string>
     */
    private static function uniqueColumnKeys(array $columns): array
    {
        $keys = [];
        $seen = [];

        foreach ($columns as $column) {
            $name = $column->name;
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

    private function authenticate(
        string $username,
        string $password,
        string $database,
        int $charsetId,
        float $connectTimeout,
        TlsConfig $tls,
    ): void {
        $deadline = hrtime(true) + (int) ($connectTimeout * 1_000_000_000);
        $packet = $this->stream->readPacket($deadline, 'MySQL handshake timed out', 0);
        $payload = $packet['payload'];

        if ($payload === '') {
            throw new ProtocolException('Empty MySQL handshake packet');
        }

        if (ord($payload[0]) === Protocol::AUTH_ERR) {
            throw ErrorMapper::mapPacket($payload, null);
        }

        $handshake = Handshake::parseServerHandshake($payload);
        $useSsl = false;

        if ($tls->isEnabled()) {
            if ($handshake->supports(Protocol::CLIENT_SSL)) {
                $useSsl = true;
            } elseif ($tls->requiresEncryption()) {
                throw new ConnectionException(\sprintf(
                    "MySQL server does not support TLS but sslmode '%s' requires encryption",
                    $tls->mode,
                ));
            }
        }

        $sequence = ($packet['sequence'] + 1) & 0xFF;

        if ($useSsl) {
            $sslRequest = Handshake::buildSslRequest($handshake, $database, $charsetId);
            $this->stream->writePacket(
                $sslRequest['payload'],
                $sequence,
                $deadline,
                'MySQL SSL request write timed out',
            );
            $this->stream->enableTls($tls, $deadline);
            $response = Handshake::buildHandshakeResponse(
                $handshake,
                $username,
                $password,
                $database,
                $charsetId,
                true,
            );
        } else {
            $response = Handshake::buildHandshakeResponse(
                $handshake,
                $username,
                $password,
                $database,
                $charsetId,
            );
        }

        $this->capabilities = $response['capabilities'];
        $this->deprecateEof = ($this->capabilities & Protocol::CLIENT_DEPRECATE_EOF) !== 0;
        $this->stream->writePacket($response['payload'], $sequence, $deadline, 'MySQL handshake write timed out');

        $plugin = $handshake->authPluginName !== '' ? $handshake->authPluginName : 'mysql_native_password';
        $salt = $handshake->authPluginData;

        while (true) {
            $packet = $this->stream->readPacket($deadline, 'MySQL authentication timed out', $sequence);
            $payload = $packet['payload'];
            $sequence = ($packet['sequence'] + 1) & 0xFF;

            if ($payload === '') {
                throw new ProtocolException('Empty MySQL authentication packet');
            }

            $header = ord($payload[0]);

            if ($header === 0x00) {
                Handshake::parseOkPacket($payload);

                return;
            }

            if ($header === Protocol::AUTH_ERR) {
                throw ErrorMapper::mapPacket($payload, null);
            }

            if ($header === Protocol::AUTH_SWITCH) {
                $switch = Handshake::parseAuthSwitchRequest($payload);
                $plugin = $switch['plugin'];
                $salt = $switch['salt'];
                $authResponse = Auth::scramble($plugin, $password, $salt);
                $this->stream->writePacket($authResponse, $sequence, $deadline, 'MySQL authentication write timed out');
                continue;
            }

            if ($header === Protocol::AUTH_MORE_DATA) {
                $data = substr($payload, 1);

                if ($data === Protocol::AUTH_FAST_AUTH_SUCCESS) {
                    continue;
                }

                if ($data === Protocol::AUTH_FULL_AUTH_REQUIRED) {
                    if (!$useSsl && !$this->allowPublicKeyRetrieval) {
                        throw new ConnectionException(
                            'MySQL caching_sha2_password full authentication over plaintext requires TLS or allow_public_key_retrieval',
                        );
                    }

                    $this->performFullAuthentication($password, $salt, $sequence, $deadline);
                    continue;
                }

                throw new ProtocolException('Unexpected MySQL authentication continuation data');
            }

            throw new ProtocolException('Unexpected MySQL authentication packet');
        }
    }

    private function performFullAuthentication(
        string $password,
        string $salt,
        int &$sequence,
        int $deadline,
    ): void {
        if (!function_exists('openssl_public_encrypt')) {
            throw new ConnectionException('MySQL caching_sha2_password full authentication requires the openssl extension');
        }

        $this->stream->writePacket(
            Protocol::AUTH_REQUEST_PUBLIC_KEY,
            $sequence,
            $deadline,
            'MySQL authentication write timed out',
        );
        $packet = $this->stream->readPacket($deadline, 'MySQL authentication timed out', $sequence);
        $payload = $packet['payload'];
        $sequence = ($packet['sequence'] + 1) & 0xFF;

        if ($payload === '') {
            throw new ProtocolException('Empty MySQL public key packet');
        }

        if (ord($payload[0]) === Protocol::AUTH_ERR) {
            throw ErrorMapper::mapPacket($payload, null);
        }

        $publicKey = ord($payload[0]) === Protocol::AUTH_MORE_DATA ? substr($payload, 1) : $payload;
        $scrambled = Auth::xorWithSalt($password . "\x00", $salt);
        $encrypted = '';
        // Invalid key/certificate material is expected input; failure is reported via false.
        $encryptedOk = @openssl_public_encrypt(
            $scrambled,
            $encrypted,
            $publicKey,
            OPENSSL_PKCS1_OAEP_PADDING,
        );

        if (!$encryptedOk) {
            throw new ConnectionException('Failed to encrypt password for MySQL caching_sha2_password authentication');
        }

        $this->stream->writePacket($encrypted, $sequence, $deadline, 'MySQL authentication write timed out');
    }

    private function assertOpen(): void
    {
        if ($this->isClosed()) {
            throw new ConnectionException('MySQL connection is closed');
        }
    }

    private function markBroken(): void
    {
        $this->closed = true;
        $this->statements->clear();
        $this->releaseTransactionLock();
        $this->stream->close();
    }

    private static function resolveHost(ConnectionOptions $options): string
    {
        $optionHost = $options->getOption('host');

        if ($optionHost !== null) {
            if (!\is_string($optionHost) || \trim($optionHost) === '') {
                throw new ConnectionException('Invalid MySQL host option: expected a non-empty string');
            }
        }

        if ($options->host === '' || $options->host === '127.0.0.1') {
            if (\is_string($optionHost) && \trim($optionHost) !== '') {
                return \trim($optionHost);
            }
        }

        return $options->host !== '' ? $options->host : '127.0.0.1';
    }

    private static function parseTimeout(mixed $value, string $name, float $default): float
    {
        if (\is_int($value) || \is_float($value)) {
            $timeout = (float) $value;
        } elseif (\is_string($value) && \is_numeric(\trim($value))) {
            $timeout = (float) \trim($value);
        } elseif ($value === null) {
            $timeout = $default;
        } else {
            throw new ConnectionException(\sprintf('Invalid MySQL %s option', $name));
        }

        if (!\is_finite($timeout) || $timeout <= 0.0) {
            throw new ConnectionException(\sprintf('MySQL %s must be a positive number', $name));
        }

        return $timeout;
    }

    private static function parseBoolOption(mixed $value, string $name): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        if ($value === 0 || $value === 1) {
            return $value === 1;
        }

        if (\is_string($value)) {
            $normalized = \strtolower(\trim($value));

            if (\in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }

            if (\in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }

        throw new ConnectionException(\sprintf('MySQL %s option must be a boolean', $name));
    }

    private static function parseStatementCacheSize(mixed $value): int
    {
        if ($value === null) {
            return self::DEFAULT_STATEMENT_CACHE_SIZE;
        }

        if (\is_int($value)) {
            $size = $value;
        } elseif (\is_string($value) && \preg_match('/^-?\d+$/D', \trim($value)) === 1) {
            $size = (int) \trim($value);
        } else {
            throw new ConnectionException('Invalid MySQL statement_cache_size option');
        }

        if ($size < 0) {
            throw new ConnectionException('MySQL statement_cache_size must be a non-negative integer');
        }

        return $size;
    }

    private static function charsetId(string $charset): int
    {
        return match (strtolower($charset)) {
            'utf8mb4', 'utf8mb4_general_ci' => Protocol::CHARSET_UTF8MB4,
            'utf8', 'utf8mb3', 'utf8mb3_general_ci', 'utf8_general_ci' => 33,
            'latin1', 'latin1_swedish_ci' => 8,
            'ascii', 'ascii_general_ci' => 11,
            'binary' => 63,
            default => Protocol::CHARSET_UTF8MB4,
        };
    }
}
