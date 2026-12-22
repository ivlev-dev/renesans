<?php

declare(strict_types=1);

error_reporting(E_ALL);

$configJson = $argv[1] ?? '';
$config = json_decode($configJson, true, 512, JSON_THROW_ON_ERROR);
$transcript = (string) ($config['transcript'] ?? '');
$mode = (string) ($config['mode'] ?? 'plain');
$cert = isset($config['cert']) ? (string) $config['cert'] : null;
$key = isset($config['key']) ? (string) $config['key'] : null;
$auth = isset($config['auth']) && is_array($config['auth']) ? $config['auth'] : null;
$username = isset($config['username']) ? (string) $config['username'] : null;
$password = isset($config['password']) ? (string) $config['password'] : null;
$authFail = (bool) ($config['auth_fail'] ?? false);
$plainChallenge = (bool) ($config['plain_challenge'] ?? false);
$ehloFail = isset($config['ehlo_fail']) ? (int) $config['ehlo_fail'] : null;
$capabilities = isset($config['capabilities']) && is_array($config['capabilities'])
    ? array_values(array_map('strval', $config['capabilities']))
    : ['SIZE 10485760', '8BITMIME'];
$closeOn = isset($config['close_on']) ? (string) $config['close_on'] : null;
$delayOn = isset($config['delay_on']) ? (string) $config['delay_on'] : null;
$delaySeconds = isset($config['delay_seconds']) ? (float) $config['delay_seconds'] : 0.0;
$failOn = isset($config['fail_on']) ? (string) $config['fail_on'] : null;
$failCode = isset($config['fail_code']) ? (int) $config['fail_code'] : 550;
$failMessage = isset($config['fail_message']) ? (string) $config['fail_message'] : 'Scripted failure';
$greeting = isset($config['greeting']) ? (string) $config['greeting'] : '220 test.local ESMTP ready';

/**
 * @param array<array-key, mixed> $entry
 */
function writeTranscript(string $path, array $entry): void
{
    if ($path === '') {
        return;
    }

    file_put_contents(
        $path,
        json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        FILE_APPEND | LOCK_EX,
    );
}

function reply(mixed $client, string $line): void
{
    fwrite($client, $line . "\r\n");
    fflush($client);
}

function matchCommand(string $line, ?string $prefix): bool
{
    if ($prefix === null) {
        return false;
    }

    return stripos(ltrim($line), $prefix) === 0;
}

$contextOptions = [];

if ($mode !== 'plain' && $cert !== null && $key !== null) {
    $contextOptions['ssl'] = [
        'local_cert' => $cert,
        'local_pk' => $key,
        'verify_peer' => false,
        'allow_self_signed' => true,
    ];
}

$context = stream_context_create($contextOptions);
$errno = 0;
$errstr = '';
$server = stream_socket_server(
    'tcp://127.0.0.1:0',
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context,
);

if ($server === false) {
    fwrite(STDERR, "Failed to bind: [$errno] $errstr\n");
    exit(1);
}

$address = stream_socket_get_name($server, false);

if (!is_string($address)) {
    fwrite(STDERR, "Failed to resolve bound address\n");
    exit(1);
}

$port = (int) substr($address, strrpos($address, ':') + 1);
fwrite(STDOUT, $port . "\n");
fflush(STDOUT);

while (true) {
    $client = @stream_socket_accept($server, -1);

    if ($client === false) {
        break;
    }

    stream_set_blocking($client, true);
    $tlsActive = false;

    if ($mode === 'tls') {
        $result = @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);

        if ($result !== true) {
            @fclose($client);
            continue;
        }

        $tlsActive = true;
    }

    reply($client, $greeting);

    while (true) {
        $line = fgets($client);

        if ($line === false) {
            break;
        }

        $trimmed = rtrim($line, "\r\n");
        writeTranscript($transcript, ['type' => 'command', 'line' => $trimmed]);

        if (matchCommand($trimmed, $closeOn)) {
            break;
        }

        if (matchCommand($trimmed, $delayOn)) {
            usleep((int) ($delaySeconds * 1_000_000));
        }

        $upper = strtoupper($trimmed);

        if (str_starts_with($upper, 'EHLO')) {
            if ($ehloFail !== null) {
                reply($client, $ehloFail . ' EHLO not supported');
                continue;
            }

            $caps = $capabilities;

            if ($mode === 'starttls' && !$tlsActive) {
                array_unshift($caps, 'STARTTLS');
            }

            if ($auth !== null) {
                $caps[] = $auth === [] ? 'AUTH' : 'AUTH ' . implode(' ', $auth);
            }

            $lines = array_merge(['test.local greets you'], $caps);

            foreach ($lines as $index => $capLine) {
                $last = $index === count($lines) - 1;
                reply($client, '250' . ($last ? ' ' : '-') . $capLine);
            }

            continue;
        }

        if (str_starts_with($upper, 'HELO')) {
            reply($client, '250 test.local');

            continue;
        }

        if ($upper === 'STARTTLS') {
            if ($mode !== 'starttls' || $tlsActive) {
                reply($client, '454 4.7.0 TLS not available');
                continue;
            }

            reply($client, '220 2.0.0 Ready to start TLS');
            $result = @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);

            if ($result !== true) {
                break;
            }

            $tlsActive = true;

            continue;
        }

        if (str_starts_with($upper, 'AUTH')) {
            if ($auth === null) {
                reply($client, '503 5.5.1 AUTH not available');
                continue;
            }

            if ($authFail) {
                reply($client, '535 5.7.8 Authentication failed');
                continue;
            }

            if (preg_match('/^AUTH\s+PLAIN(?:\s+(\S+))?$/i', $trimmed, $matches) === 1) {
                $payload = $matches[1] ?? null;

                if ($payload === null || $plainChallenge) {
                    reply($client, '334 ');
                    $payloadLine = fgets($client);

                    if ($payloadLine === false) {
                        break;
                    }

                    $payload = trim($payloadLine);
                    writeTranscript($transcript, ['type' => 'command', 'line' => $payload]);
                }

                $decoded = base64_decode($payload, true);
                $parts = $decoded === false ? [] : explode("\0", $decoded);
                $plainUser = count($parts) === 3 ? $parts[1] : null;
                $plainPassword = count($parts) === 3 ? $parts[2] : null;

                if (!authMatches($plainUser, $plainPassword, $username, $password)) {
                    reply($client, '535 5.7.8 Authentication failed');
                    continue;
                }

                reply($client, '235 2.7.0 Authentication successful');

                continue;
            }

            if (preg_match('/^AUTH\s+LOGIN$/i', $trimmed) === 1) {
                reply($client, '334 VXNlcm5hbWU6');
                $userLine = fgets($client);

                if ($userLine === false) {
                    break;
                }

                $encodedUser = trim($userLine);
                writeTranscript($transcript, ['type' => 'command', 'line' => $encodedUser]);
                reply($client, '334 UGFzc3dvcmQ6');
                $passwordLine = fgets($client);

                if ($passwordLine === false) {
                    break;
                }

                $encodedPassword = trim($passwordLine);
                writeTranscript($transcript, ['type' => 'command', 'line' => $encodedPassword]);
                $user = base64_decode($encodedUser, true);
                $pass = base64_decode($encodedPassword, true);

                if ($user === false || $pass === false || !authMatches($user, $pass, $username, $password)) {
                    reply($client, '535 5.7.8 Authentication failed');
                    continue;
                }

                reply($client, '235 2.7.0 Authentication successful');

                continue;
            }

            reply($client, '504 5.5.4 Unrecognized authentication type');

            continue;
        }

        if (str_starts_with($upper, 'MAIL FROM:')) {
            if ($failOn === 'MAIL') {
                reply($client, $failCode . ' ' . $failMessage);
                continue;
            }

            reply($client, '250 2.1.0 Sender OK');

            continue;
        }

        if (str_starts_with($upper, 'RCPT TO:')) {
            if ($failOn === 'RCPT') {
                reply($client, $failCode . ' ' . $failMessage);
                continue;
            }

            reply($client, '250 2.1.5 Recipient OK');

            continue;
        }

        if ($upper === 'DATA') {
            if ($failOn === 'DATA') {
                reply($client, $failCode . ' ' . $failMessage);
                continue;
            }

            reply($client, '354 End data with <CR><LF>.<CR><LF>');
            $data = '';

            while (true) {
                $dataLine = fgets($client);

                if ($dataLine === false) {
                    break;
                }

                if ($dataLine === ".\r\n" || $dataLine === ".\n") {
                    break;
                }

                $data .= $dataLine;
            }

            writeTranscript($transcript, ['type' => 'data', 'content' => $data]);

            if ($failOn === 'DATA_END') {
                reply($client, $failCode . ' ' . $failMessage);
                continue;
            }

            reply($client, '250 2.0.0 Queued');

            continue;
        }

        if ($upper === 'QUIT') {
            reply($client, '221 2.0.0 Bye');
            break;
        }

        reply($client, '500 5.5.1 Command unrecognized');
    }

    if (is_resource($client)) {
        @fclose($client);
    }
}

function authMatches(?string $user, ?string $password, ?string $expectedUser, ?string $expectedPassword): bool
{
    if ($user === null || $password === null) {
        return false;
    }

    if ($expectedUser !== null && $user !== $expectedUser) {
        return false;
    }

    if ($expectedPassword !== null && $password !== $expectedPassword) {
        return false;
    }

    return true;
}
