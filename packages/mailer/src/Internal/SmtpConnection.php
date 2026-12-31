<?php

declare(strict_types=1);

namespace Renesans\Mailer\Internal;

use Renesans\Mailer\Exception\SmtpException;
use Renesans\Mailer\Exception\TransportException;
use Renesans\Mailer\Transport\SmtpEncryption;
use Renesans\Mailer\Transport\SmtpOptions;
use Throwable;

use function Renesans\Coroutine\streamIsEof;

final class SmtpConnection
{
    private const READ_CHUNK_SIZE = 8192;

    private const MAX_RESPONSE_LINES = 200;

    /**
     * @var resource|null
     */
    private mixed $stream;

    private string $buffer = '';

    private int $bufferOffset = 0;

    private bool $closed = false;

    /**
     * @param resource $stream
     */
    private function __construct(mixed $stream, private readonly SmtpOptions $options)
    {
        $this->stream = $stream;
    }

    public static function connect(SmtpOptions $options): self
    {
        $contextOptions = [
            'socket' => [
                'tcp_nodelay' => true,
            ],
            'ssl' => self::sslOptions($options),
        ];
        $context = stream_context_create($contextOptions);
        $host = self::formatHost($options->host);
        $address = 'tcp://' . $host . ':' . $options->port;
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $stream = @stream_socket_client(
            $address,
            $errno,
            $errstr,
            0.0,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            $context,
        );

        if ($stream === false) {
            throw new TransportException(
                sprintf('Failed to connect to SMTP server %s:%d: [%d] %s', $options->host, $options->port, $errno, $errstr),
                'connect',
            );
        }

        try {
            stream_set_blocking($stream, false);
            SmtpIo::await(false, $stream, self::deadline($options), 'connect');

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if (@stream_socket_get_name($stream, true) === false) {
                throw new TransportException('Failed to connect to SMTP server', 'connect');
            }

            $connection = new self($stream, $options);

            if ($options->encryption === SmtpEncryption::Tls) {
                $connection->enableTls('tls');
            }

            return $connection;
        } catch (Throwable $error) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            throw $error;
        }
    }

    public function enableTls(string $stage): void
    {
        $deadline = self::deadline($this->options);

        while (true) {
            if ($this->closed || !is_resource($this->stream)) {
                throw new TransportException('SMTP connection is closed', $stage);
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $result = @stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);

            if ($result === true) {
                return;
            }

            if ($result === false) {
                $errors = [];

                while (($error = openssl_error_string()) !== false) {
                    $errors[] = $error;
                }

                $message = 'SMTP TLS handshake failed';

                if ($errors !== []) {
                    $message .= ': ' . implode('; ', array_slice($errors, -3));
                }

                throw new TransportException($message, $stage);
            }

            SmtpIo::await(true, $this->stream, $deadline, $stage);
        }
    }

    public function writeLine(string $line, string $stage): void
    {
        $this->write($line . "\r\n", $stage);
    }

    public function write(string $data, string $stage): void
    {
        if ($data === '') {
            return;
        }

        $deadline = self::deadline($this->options);
        $total = strlen($data);
        $offset = 0;

        while ($offset < $total) {
            if ($this->closed || !is_resource($this->stream)) {
                throw new TransportException('SMTP connection is closed', $stage);
            }

            $chunk = $offset === 0 && $total <= 65536 ? $data : substr($data, $offset, 65536);
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @fwrite($this->stream, $chunk);

            if ($written === false) {
                throw new TransportException('Failed to write to SMTP server', $stage);
            }

            if ($written > 0) {
                $offset += $written;

                continue;
            }

            if (feof($this->stream)) {
                throw new TransportException('SMTP connection closed by peer', $stage);
            }

            SmtpIo::await(false, $this->stream, $deadline, $stage);
        }
    }

    public function readResponse(string $stage): SmtpResponse
    {
        $deadline = self::deadline($this->options);
        $lines = [];
        $code = null;
        $count = 0;

        while (true) {
            $line = $this->readLine($deadline, $stage);
            $count++;

            if ($count > self::MAX_RESPONSE_LINES) {
                throw new SmtpException('SMTP response has too many lines', null, $stage);
            }

            $lineLength = strlen($line);

            if (
                $lineLength < 3
                || $line[0] < '1'
                || $line[0] > '5'
                || $line[1] < '0'
                || $line[1] > '9'
                || $line[2] < '0'
                || $line[2] > '9'
            ) {
                throw new SmtpException('Malformed SMTP response line', null, $stage);
            }

            $lineCode = ((ord($line[0]) - 48) * 100) + ((ord($line[1]) - 48) * 10) + (ord($line[2]) - 48);

            if ($lineLength === 3) {
                $separator = ' ';
                $text = '';
            } else {
                $separator = $line[3];

                if ($separator !== ' ' && $separator !== '-') {
                    throw new SmtpException('Malformed SMTP response line', null, $stage);
                }

                $text = $lineLength === 4 ? '' : substr($line, 4);
            }

            if ($code === null) {
                $code = $lineCode;
            } elseif ($lineCode !== $code) {
                throw new SmtpException('Inconsistent SMTP multiline response codes', null, $stage);
            }

            $lines[] = $text;

            if ($separator === ' ') {
                return new SmtpResponse($code, $lines);
            }
        }
    }

    public function close(): void
    {
        $this->closed = true;

        if (is_resource($this->stream)) {
            fclose($this->stream);
        }

        $this->stream = null;
        $this->buffer = '';
        $this->bufferOffset = 0;
    }

    private function readLine(int $deadline, string $stage): string
    {
        while (true) {
            $bufferLength = strlen($this->buffer);

            if ($this->bufferOffset < $bufferLength) {
                $position = strpos($this->buffer, "\n", $this->bufferOffset);

                if ($position !== false) {
                    $lineEnd = $position;

                    if ($lineEnd > $this->bufferOffset && $this->buffer[$lineEnd - 1] === "\r") {
                        $lineEnd--;
                    }

                    $line = substr($this->buffer, $this->bufferOffset, $lineEnd - $this->bufferOffset);
                    $this->bufferOffset = $position + 1;

                    if ($this->bufferOffset >= $bufferLength) {
                        $this->buffer = '';
                        $this->bufferOffset = 0;
                    }

                    return $line;
                }
            }

            if ($bufferLength - $this->bufferOffset > $this->options->maxResponseLineBytes) {
                throw new SmtpException('SMTP response line too long', null, $stage);
            }

            $this->fill($deadline, $stage);
        }
    }

    private function fill(int $deadline, string $stage): void
    {
        if ($this->closed || !is_resource($this->stream)) {
            throw new TransportException('SMTP connection is closed', $stage);
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $chunk = @fread($this->stream, self::READ_CHUNK_SIZE);

        if ($chunk === false) {
            throw new TransportException('Failed to read from SMTP server', $stage);
        }

        if ($chunk !== '') {
            $this->buffer .= $chunk;

            return;
        }

        if (streamIsEof($this->stream)) {
            throw new TransportException('SMTP connection closed by peer', $stage);
        }

        SmtpIo::await(true, $this->stream, $deadline, $stage);
    }

    private static function deadline(SmtpOptions $options): int
    {
        return hrtime(true) + max(1, (int) ($options->timeout * 1_000_000_000));
    }

    private static function formatHost(string $host): string
    {
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            return '[' . $host . ']';
        }

        return $host;
    }

    /**
     * @return array<string, mixed>
     */
    private static function sslOptions(SmtpOptions $options): array
    {
        $ssl = [
            'verify_peer' => $options->verifyPeer,
            'verify_peer_name' => $options->verifyPeer && $options->verifyPeerName,
            'allow_self_signed' => $options->allowSelfSigned,
            'peer_name' => $options->peerName ?? $options->host,
            'SNI_enabled' => true,
        ];

        if ($options->caFile !== null) {
            $ssl['cafile'] = $options->caFile;
        }

        return $ssl;
    }
}
