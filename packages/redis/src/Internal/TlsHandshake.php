<?php

declare(strict_types=1);

namespace Renesans\Redis\Internal;

use Renesans\Redis\Exception\ConnectionException;
use Renesans\Redis\Exception\TimeoutException;
use Renesans\Redis\Exception\TlsException;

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
            throw new TlsException('Redis connection is closed during TLS handshake');
        }

        if (!$config->isEnabled()) {
            return;
        }

        self::clearOpenSslErrors();

        while (true) {
            if (!\is_resource($stream)) {
                throw new TlsException('Redis connection closed during TLS handshake');
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $result = @\stream_socket_enable_crypto($stream, true, $config->cryptoMethod());

            if ($result === true) {
                return;
            }

            if ($result === false) {
                $errors = self::drainOpenSslErrors();
                $message = 'Redis TLS handshake failed';

                if ($errors !== []) {
                    $message .= ': ' . \implode('; ', \array_slice($errors, -3));
                }

                throw new TlsException($message);
            }

            if (streamIsEof($stream)) {
                throw new TlsException('Redis connection closed during TLS handshake');
            }

            try {
                Io::await(true, $stream, $deadline, 'Redis TLS handshake timed out');
            } catch (TimeoutException $error) {
                throw new TlsException('Redis TLS handshake timed out', 0, $error);
            } catch (ConnectionException $error) {
                throw new TlsException('Redis TLS handshake failed: ' . $error->getMessage(), 0, $error);
            }
        }
    }

    private static function clearOpenSslErrors(): void
    {
        while (\openssl_error_string() !== false) {
        }
    }

    /**
     * @return list<string>
     */
    private static function drainOpenSslErrors(): array
    {
        $errors = [];

        while (($error = \openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        return $errors;
    }
}
