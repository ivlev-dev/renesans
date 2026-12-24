<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql;

use Renesans\Coroutine\Coroutine;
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

    private ?string $lastInsertId = null;

    private readonly StatementCache $statements;

    private function __construct(
        private readonly PacketStream $stream,
        EventLoop $loop,
        private readonly float $requestTimeout,
        int $statementCacheSize,
    ) {
        unset($loop);
        $this->statements = new StatementCache($statementCacheSize);
    }

    public static function connect(ConnectionOptions $options, ?EventLoop $loop = null): self
    {
        $loop ??= Coroutine::getCurrent()?->getLoop() ?? Loop::get();
        $host = $options->host !== '' ? $options->host : '127.0.0.1';
        $port = $options->port > 0 ? $options->port : self::DEFAULT_PORT;
        $socket = $options->getOption('socket');
        $address = is_string($socket) && $socket !== ''
            ? 'unix://' . $socket
            : 'tcp://' . $host . ':' . $port;
        $connectTimeout = (float) $options->getOption('connect_timeout', 5.0);
        $requestTimeout = (float) $options->getOption('request_timeout', 30.0);

        if ($connectTimeout <= 0.0) {
            $connectTimeout = 5.0;
        }

        if ($requestTimeout <= 0.0) {
            $requestTimeout = 30.0;
        }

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
        $depthBefore = $this->transactionDepth;
        $this->beginTransaction();

        try {
            $result = $callback($this);

            if ($this->transactionDepth > $depthBefore) {
                $this->commit();
            }

            return $result;
        } catch (\Throwable $error) {
            if ($this->transactionDepth > $depthBefore) {
                try {
                    $this->rollBack();
                } catch (\Throwable) {
                    // Best-effort rollback on failure; preserve and rethrow the original error.
                }
            }

            throw $error;
        }
    }

    public function beginTransaction(): void
    {
        $this->assertOpen();
        $depth = $this->transactionDepth;

        if ($depth === 0) {
            $this->run('BEGIN', []);
            $this->transactionDepth = 1;

            return;
        }

        $savepoint = 'sp_' . $depth;
        $this->run('SAVEPOINT ' . $savepoint, []);
        $this->transactionDepth = $depth + 1;
    }

    public function commit(): void
    {
        $this->assertOpen();

        if ($this->transactionDepth === 0) {
            throw new QueryException('No active transaction to commit');
        }

        if ($this->transactionDepth === 1) {
            $this->run('COMMIT', []);
            $this->transactionDepth = 0;

            return;
        }

        $savepoint = 'sp_' . ($this->transactionDepth - 1);
        $this->run('RELEASE SAVEPOINT ' . $savepoint, []);
        $this->transactionDepth--;
    }

    public function rollBack(): void
    {
        $this->assertOpen();

        if ($this->transactionDepth === 0) {
            throw new QueryException('No active transaction to roll back');
        }

        if ($this->transactionDepth === 1) {
            $this->run('ROLLBACK', []);
            $this->transactionDepth = 0;

            return;
        }

        $savepoint = 'sp_' . ($this->transactionDepth - 1);
        $this->run('ROLLBACK TO SAVEPOINT ' . $savepoint, []);
        $this->transactionDepth--;
    }

    public function inTransaction(): bool
    {
        return $this->transactionDepth > 0;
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

        $this->transactionDepth = 0;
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
        Coroutine::requireCurrent();

        $compiledSql = $sql;
        $compiledParams = [];

        if ($params !== []) {
            $compiled = SqlParameterCompiler::compile($sql, $params, false);
            $compiledSql = $compiled['sql'];
            $compiledParams = $compiled['params'];
        }

        $deadline = hrtime(true) + (int) ($this->requestTimeout * 1_000_000_000);

        try {
            if ($compiledParams === []) {
                $sequence = 0;
                $this->stream->writePacket(
                    chr(Protocol::COM_QUERY) . $compiledSql,
                    $sequence,
                    $deadline,
                );

                return $this->readCommandResponse($compiledSql, false, $deadline);
            }

            return $this->runPrepared($compiledSql, $compiledParams, $deadline);
        } catch (ProtocolException $error) {
            $this->markBroken();
            throw new QueryException('MySQL protocol error: ' . $error->getMessage(), $compiledSql, $error);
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
            $result = $this->readCommandResponse($sql, true, $deadline);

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
        $packet = $this->stream->readPacket($deadline);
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
            $this->readColumnDefinitions($numParams, $deadline, $sql);
        }

        if ($numColumns > 0) {
            $this->readColumnDefinitions($numColumns, $deadline, $sql);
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

    private function readCommandResponse(string $sql, bool $binary, ?int $deadline): Result
    {
        $packet = $this->stream->readPacket($deadline);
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

        $columns = $this->readColumnDefinitions($columnCount, $deadline, $sql);
        $rows = [];

        while (true) {
            $rowPacket = $this->stream->readPacket($deadline);
            $rowPayload = $rowPacket['payload'];

            if ($rowPayload === '') {
                throw new ProtocolException('Empty MySQL resultset packet');
            }

            if ($this->isResultTerminator($rowPayload)) {
                break;
            }

            $rows[] = $binary
                ? ResultDecoder::decodeBinaryRow($rowPayload, $columns)
                : ResultDecoder::decodeTextRow($rowPayload, $columns);
        }

        return new Result($rows, 0, null);
    }

    /**
     * @return list<ColumnDefinition>
     */
    private function readColumnDefinitions(int $count, ?int $deadline, string $sql): array
    {
        $columns = [];

        for ($i = 0; $i < $count; $i++) {
            $packet = $this->stream->readPacket($deadline);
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
            $terminator = $this->stream->readPacket($deadline);

            if ($terminator['payload'] === '') {
                throw new ProtocolException('Empty MySQL column definition terminator');
            }
        }

        return $columns;
    }

    private function isResultTerminator(string $payload): bool
    {
        $first = ord($payload[0]);

        if ($this->deprecateEof) {
            return $first === 0xFE;
        }

        return $first === 0xFE && strlen($payload) < 9;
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
        $packet = $this->stream->readPacket($deadline, 'MySQL handshake timed out');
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
            $packet = $this->stream->readPacket($deadline, 'MySQL authentication timed out');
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
        int $sequence,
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
        $packet = $this->stream->readPacket($deadline, 'MySQL authentication timed out');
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
        $this->transactionDepth = 0;
        $this->stream->close();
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
