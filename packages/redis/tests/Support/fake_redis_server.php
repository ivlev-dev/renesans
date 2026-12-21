<?php

declare(strict_types=1);

error_reporting(E_ALL);

$config = json_decode((string) ($argv[1] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
$unixSocket = isset($config['unix_socket']) && is_string($config['unix_socket'])
    ? $config['unix_socket']
    : null;
$cert = isset($config['cert']) && is_string($config['cert']) ? $config['cert'] : null;
$key = isset($config['key']) && is_string($config['key']) ? $config['key'] : null;
$logFile = isset($config['log_file']) && is_string($config['log_file']) ? $config['log_file'] : null;

if ($unixSocket !== null) {
    @unlink($unixSocket);
    $address = 'unix://' . $unixSocket;
} else {
    $address = 'tcp://127.0.0.1:0';
}

$context = null;

if ($cert !== null && $key !== null) {
    $context = stream_context_create([
        'ssl' => [
            'local_cert' => $cert,
            'local_pk' => $key,
            'verify_peer' => false,
            'allow_self_signed' => true,
        ],
    ]);
}

$flags = STREAM_SERVER_BIND | STREAM_SERVER_LISTEN;
$server = $context !== null
    ? @stream_socket_server($address, $errno, $errstr, $flags, $context)
    : @stream_socket_server($address, $errno, $errstr, $flags);

if ($server === false) {
    fwrite(STDERR, "Failed to bind fake Redis server: [$errno] $errstr\n");
    exit(1);
}

if ($unixSocket !== null) {
    fwrite(STDOUT, "unix\n");
} else {
    $name = stream_socket_get_name($server, false);

    if (!is_string($name)) {
        exit(1);
    }

    $separator = strrpos($name, ':');

    if ($separator === false) {
        exit(1);
    }

    fwrite(STDOUT, substr($name, $separator + 1) . "\n");
}

fflush(STDOUT);

/**
 * @param resource $stream
 */
function fakeReadLine($stream): ?string
{
    $line = @fgets($stream);

    if (!is_string($line) || !str_ends_with($line, "\r\n")) {
        return null;
    }

    return substr($line, 0, -2);
}

/**
 * @param resource $stream
 * @return list<string>|null
 */
function fakeReadCommand($stream): ?array
{
    $header = fakeReadLine($stream);

    if ($header === null || $header === '' || $header[0] !== '*') {
        return null;
    }

    $count = (int) substr($header, 1);

    if ($count < 1 || $count > 1024) {
        return null;
    }

    $args = [];

    for ($index = 0; $index < $count; $index++) {
        $lengthLine = fakeReadLine($stream);

        if ($lengthLine === null || $lengthLine === '' || $lengthLine[0] !== '$') {
            return null;
        }

        $length = (int) substr($lengthLine, 1);

        if ($length < 0 || $length > 1048576) {
            return null;
        }

        $payload = '';
        $needed = $length + 2;

        while (strlen($payload) < $needed) {
            $chunk = @fread($stream, $needed - strlen($payload));

            if (!is_string($chunk) || $chunk === '') {
                return null;
            }

            $payload .= $chunk;
        }

        if (!str_ends_with($payload, "\r\n")) {
            return null;
        }

        $args[] = substr($payload, 0, $length);
    }

    return $args;
}

/**
 * @param resource $stream
 */
function fakeWriteAll($stream, string $data): void
{
    $offset = 0;
    $length = strlen($data);

    while ($offset < $length) {
        $written = @fwrite($stream, substr($data, $offset));

        if ($written === false || $written === 0) {
            return;
        }

        $offset += $written;
    }
}

function fakeBulk(?string $value): string
{
    if ($value === null) {
        return "$-1\r\n";
    }

    return '$' . strlen($value) . "\r\n" . $value . "\r\n";
}

/**
 * @param list<string> $args
 * @param array<string, mixed> $config
 */
function fakeDispatch(array $args, array $config, bool &$authenticated): string
{
    $command = strtoupper($args[0]);
    $expectedUsername = isset($config['username']) && is_string($config['username'])
        ? $config['username']
        : null;
    $expectedPassword = isset($config['password']) && is_string($config['password'])
        ? $config['password']
        : null;

    switch ($command) {
        case 'AUTH':
            if ($expectedPassword === null && $expectedUsername === null) {
                return "-ERR AUTH <password> called without any password configured for the default user\r\n";
            }

            if ($expectedUsername !== null) {
                $valid = count($args) === 3
                    && hash_equals($expectedUsername, $args[1])
                    && hash_equals($expectedPassword ?? '', $args[2]);
            } else {
                $valid = count($args) === 2 && hash_equals($expectedPassword ?? '', $args[1]);
            }

            if ($valid) {
                $authenticated = true;

                return "+OK\r\n";
            }

            return "-WRONGPASS invalid username-password pair or user is disabled\r\n";

        case 'HELLO':
            if (!$authenticated) {
                return "-NOAUTH Authentication required.\r\n";
            }

            if (($config['hello_fail'] ?? false) === true) {
                return "-ERR unknown command 'HELLO'\r\n";
            }

            if (($args[1] ?? '') !== '3') {
                return "-NOPROTO unsupported protocol version\r\n";
            }

            return "%2\r\n+server\r\n+fake-redis\r\n+proto\r\n:3\r\n";

        case 'SELECT':
        case 'CLIENT':
            return "+OK\r\n";

        case 'PING':
            return "+PONG\r\n";

        case 'ECHO':
            return fakeBulk($args[1] ?? '');

        case 'QUIT':
            return "+OK\r\n";

        default:
            return "-ERR unknown command '" . $args[0] . "'\r\n";
    }
}

while (true) {
    $client = @stream_socket_accept($server, 10);

    if ($client === false) {
        continue;
    }

    stream_set_blocking($client, true);

    if ($cert !== null && $key !== null) {
        $method = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;

        if (@stream_socket_enable_crypto($client, true, $method) !== true) {
            @fclose($client);
            continue;
        }
    }

    $authenticated = !isset($config['username']) && !isset($config['password']);

    while (true) {
        $command = fakeReadCommand($client);

        if ($command === null) {
            break;
        }

        $name = strtoupper($command[0]);

        if ($logFile !== null) {
            @file_put_contents($logFile, $name . "\n", FILE_APPEND);
        }

        fakeWriteAll($client, fakeDispatch($command, $config, $authenticated));

        if ($name === 'QUIT') {
            break;
        }
    }

    @fclose($client);
}
