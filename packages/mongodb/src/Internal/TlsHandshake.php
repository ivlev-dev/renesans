<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Internal;

use Renesans\MongoDb\Exception\ConnectionException;
use Renesans\MongoDb\Exception\TlsException;

use function Renesans\Coroutine\streamIsEof;

/**
 * @internal
 */
final class TlsHandshake
{
    private function __construct()
    {
    }

    public static function enable(mixed $stream, TlsConfig $config, int $deadline): void
    {
        if (!\is_resource($stream)) {
            throw new TlsException('MongoDB connection is closed during TLS handshake');
        }

        if (!$config->isEnabled()) {
            return;
        }

        if (!\extension_loaded('openssl')) {
            throw new TlsException('MongoDB TLS requires the openssl extension');
        }

        self::clearOpenSslErrors();

        while (true) {
            if (!\is_resource($stream)) {
                throw new TlsException('MongoDB connection closed during TLS handshake');
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $result = @\stream_socket_enable_crypto($stream, true, $config->cryptoMethod());

            if ($result === true) {
                return;
            }

            if ($result === false) {
                $errors = self::drainOpenSslErrors();
                $message = 'MongoDB TLS handshake failed';

                if ($errors !== []) {
                    $message .= ': ' . \implode('; ', \array_slice($errors, -3));
                }

                throw new TlsException($message);
            }

            if (streamIsEof($stream)) {
                throw new TlsException('MongoDB connection closed during TLS handshake');
            }

            try {
                Io::await(true, $stream, $deadline, 'MongoDB TLS handshake timed out');
            } catch (ConnectionException $error) {
                throw new TlsException('MongoDB TLS handshake timed out', 0, $error);
            }
        }
    }

    private static function clearOpenSslErrors(): void
    {
        if (!\function_exists('openssl_error_string')) {
            return;
        }

        while (\openssl_error_string() !== false) {
        }
    }

    /**
     * @return list<string>
     */
    private static function drainOpenSslErrors(): array
    {
        if (!\function_exists('openssl_error_string')) {
            return [];
        }

        $errors = [];

        while (($error = \openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        return $errors;
    }
}
