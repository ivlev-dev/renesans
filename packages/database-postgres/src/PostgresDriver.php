<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres;

use Renesans\Coroutine\Coroutine;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\DriverInterface;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Postgres\Internal\Io;
use Renesans\Database\Postgres\Internal\TlsConfig;
use Renesans\Database\Postgres\Internal\TlsHandshake;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

final class PostgresDriver implements DriverInterface
{
    private const DEFAULT_PORT = 5432;

    private const DEFAULT_CONNECT_TIMEOUT = 5.0;

    private const DEFAULT_REQUEST_TIMEOUT = 30.0;

    public function getName(): string
    {
        return 'pgsql';
    }

    public function connect(ConnectionOptions $options, ?EventLoop $loop = null): ConnectionInterface
    {
        if (Coroutine::getCurrent() === null) {
            throw new \LogicException('PostgreSQL connect must be called inside a coroutine');
        }

        $loop ??= Coroutine::requireCurrent()->getLoop();

        $host = self::resolveHost($options);

        $port = $options->port > 0 ? $options->port : self::DEFAULT_PORT;

        if ($options->database === '') {
            throw new ConnectionException('PostgreSQL database name is required');
        }

        $username = $options->username;

        if ($username === '') {
            $username = (string) $options->getOption('user', '');
        }

        if ($username === '') {
            throw new ConnectionException('PostgreSQL username is required');
        }

        $socketOption = $options->getOption('socket');
        $usesUnixSocket = (\is_string($socketOption) && $socketOption !== '') || \str_starts_with($host, '/');
        $tls = TlsConfig::fromOptions($options, $usesUnixSocket ? 'localhost' : $host);
        $statementCacheSize = self::parseStatementCacheSize(
            $options->getOption('statement_cache_size', PostgresConnection::DEFAULT_STATEMENT_CACHE_SIZE),
        );
        $connectTimeout = self::parseTimeout(
            $options->getOption('connect_timeout', self::DEFAULT_CONNECT_TIMEOUT),
            'connect_timeout',
            self::DEFAULT_CONNECT_TIMEOUT,
        );
        $requestTimeout = self::parseTimeout(
            $options->getOption('request_timeout', self::DEFAULT_REQUEST_TIMEOUT),
            'request_timeout',
            self::DEFAULT_REQUEST_TIMEOUT,
        );
        $applicationName = (string) $options->getOption('application_name', '');
        $address = self::resolveAddress($host, $port, $socketOption);

        $contextOptions = [
            'socket' => [
                'tcp_nodelay' => true,
            ],
        ];

        if ($tls->isEnabled()) {
            $contextOptions['ssl'] = $tls->contextOptions();
        }

        $context = \stream_context_create($contextOptions);
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $stream = @\stream_socket_client(
            $address,
            $errno,
            $errstr,
            0.0,
            \STREAM_CLIENT_CONNECT | \STREAM_CLIENT_ASYNC_CONNECT,
            $context,
        );

        if (!\is_resource($stream)) {
            throw new ConnectionException(
                \sprintf('Failed to connect to PostgreSQL at %s: [%d] %s', $address, $errno, $errstr),
            );
        }

        \stream_set_blocking($stream, false);

        try {
            $deadline = \hrtime(true) + (int) ($connectTimeout * 1_000_000_000);
            Io::await(false, $stream, $deadline, 'PostgreSQL connection timed out');

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if (@\stream_socket_get_name($stream, true) === false) {
                throw new ConnectionException('Failed to connect to PostgreSQL at ' . $address);
            }

            TlsHandshake::negotiate($stream, $tls, $deadline);
        } catch (\Throwable $error) {
            if (\is_resource($stream)) {
                \fclose($stream);
            }

            if ($error instanceof ConnectionException) {
                throw $error;
            }

            throw new ConnectionException('Failed to connect to PostgreSQL: ' . $error->getMessage());
        }

        try {
            return PostgresConnection::open(
                $stream,
                $loop,
                $username,
                $options->password,
                $options->database,
                $applicationName,
                $requestTimeout,
                $statementCacheSize,
            );
        } catch (\Throwable $error) {
            if (\is_resource($stream)) {
                \fclose($stream);
            }

            throw $error;
        }
    }

    private static function resolveHost(ConnectionOptions $options): string
    {
        $optionHost = $options->getOption('host');

        if ($optionHost !== null) {
            if (!\is_string($optionHost) || \trim($optionHost) === '') {
                throw new ConnectionException('Invalid PostgreSQL host option: expected a non-empty string');
            }
        }

        if ($options->host === '' || $options->host === '127.0.0.1') {
            if (\is_string($optionHost) && \trim($optionHost) !== '') {
                return \trim($optionHost);
            }
        }

        return $options->host !== '' ? $options->host : '127.0.0.1';
    }

    private static function resolveAddress(string $host, int $port, mixed $socketOption): string
    {
        if (\is_string($socketOption) && $socketOption !== '') {
            return 'unix://' . $socketOption;
        }

        if (\str_starts_with($host, '/')) {
            return 'unix://' . \rtrim($host, '/') . '/.s.PGSQL.' . $port;
        }

        $hostPart = \str_contains($host, ':') && !\str_starts_with($host, '[') ? '[' . $host . ']' : $host;

        return 'tcp://' . $hostPart . ':' . $port;
    }

    private static function parseStatementCacheSize(mixed $value): int
    {
        if ($value === null) {
            return PostgresConnection::DEFAULT_STATEMENT_CACHE_SIZE;
        }

        if (\is_int($value)) {
            $size = $value;
        } elseif (\is_string($value) && \preg_match('/^-?\d+$/D', \trim($value)) === 1) {
            $size = (int) \trim($value);
        } else {
            throw new ConnectionException('Invalid PostgreSQL statement_cache_size option');
        }

        if ($size < 0) {
            throw new ConnectionException('PostgreSQL statement_cache_size must be a non-negative integer');
        }

        return $size;
    }

    private static function parseTimeout(mixed $value, string $name, float $default): float
    {
        if (\is_int($value) || \is_float($value)) {
            $timeout = (float) $value;
        } elseif (\is_string($value) && \is_numeric($value)) {
            $timeout = (float) $value;
        } elseif ($value === null) {
            $timeout = $default;
        } else {
            throw new ConnectionException(\sprintf('Invalid PostgreSQL %s option', $name));
        }

        if (!\is_finite($timeout) || $timeout <= 0.0) {
            throw new ConnectionException(\sprintf('PostgreSQL %s must be a positive number', $name));
        }

        return $timeout;
    }
}
