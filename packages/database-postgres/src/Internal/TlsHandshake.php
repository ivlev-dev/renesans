<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Internal;

use Renesans\Coroutine\Coroutine;
use Renesans\Database\Exception\ConnectionException;

use function Renesans\Coroutine\streamIsEof;

final class TlsHandshake
{
    private function __construct()
    {
    }

    public static function negotiate(mixed $stream, TlsConfig $config, ?int $deadline): void
    {
        if (!\is_resource($stream)) {
            throw new ConnectionException('PostgreSQL stream must be a valid resource');
        }

        if (!$config->isEnabled()) {
            return;
        }

        if (!\extension_loaded('openssl')) {
            throw new ConnectionException('PostgreSQL TLS requires the openssl extension');
        }

        self::writeAll($stream, Protocol::sslRequest(), $deadline);
        $response = self::readByte($stream, $deadline);

        if ($response === 'N') {
            if ($config->requiresEncryption()) {
                throw new ConnectionException(\sprintf(
                    "PostgreSQL server does not support SSL but sslmode '%s' requires encryption",
                    $config->mode,
                ));
            }

            return;
        }

        if ($response !== 'S') {
            throw new ConnectionException('Unexpected PostgreSQL SSL negotiation response');
        }

        self::enableCrypto($stream, $config, $deadline);
    }

    private static function enableCrypto(mixed $stream, TlsConfig $config, ?int $deadline): void
    {
        while (true) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $result = @\stream_socket_enable_crypto($stream, true, $config->cryptoMethod());

            if ($result === true) {
                return;
            }

            if ($result === false) {
                $errors = [];

                if (\function_exists('openssl_error_string')) {
                    while (($error = \openssl_error_string()) !== false) {
                        $errors[] = $error;
                    }
                }

                $message = 'PostgreSQL TLS handshake failed';

                if ($errors !== []) {
                    $message .= ': ' . \implode('; ', \array_slice($errors, -3));
                }

                throw new ConnectionException($message);
            }

            Io::await(true, $stream, $deadline, 'PostgreSQL TLS handshake timed out');
        }
    }

    private static function readByte(mixed $stream, ?int $deadline): string
    {
        while (true) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $chunk = @\fread($stream, 1);

            if ($chunk === false) {
                throw new ConnectionException('Failed to read PostgreSQL SSL negotiation response');
            }

            if ($chunk !== '') {
                return $chunk;
            }

            if (streamIsEof($stream)) {
                throw new ConnectionException('PostgreSQL server closed connection during SSL negotiation');
            }

            Io::await(true, $stream, $deadline, 'PostgreSQL SSL negotiation timed out');
        }
    }

    private static function writeAll(mixed $stream, string $data, ?int $deadline): void
    {
        if (Coroutine::getCurrent() === null) {
            throw new \LogicException('PostgreSQL TLS negotiation must be called inside a coroutine');
        }

        $total = \strlen($data);
        $offset = 0;

        while ($offset < $total) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $chunk = @\fwrite($stream, $offset === 0 ? $data : \substr($data, $offset));

            if ($chunk === false) {
                throw new ConnectionException('Failed to write PostgreSQL SSL request');
            }

            if ($chunk > 0) {
                $offset += $chunk;
                continue;
            }

            if (\feof($stream)) {
                throw new ConnectionException('PostgreSQL server closed connection during SSL negotiation');
            }

            Io::await(false, $stream, $deadline, 'PostgreSQL SSL request write timed out');
        }
    }
}
