<?php

declare(strict_types=1);

$certFile = $argv[1] ?? '';
$keyFile = $argv[2] ?? '';

if ($certFile === '' || $keyFile === '') {
    fwrite(STDERR, "cert and key paths are required\n");
    exit(1);
}

$errno = 0;
$errstr = '';
$server = @stream_socket_server(
    'tcp://127.0.0.1:0',
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
);

if ($server === false) {
    fwrite(STDERR, sprintf("failed to bind WebSocket TLS test server: [%d] %s\n", $errno, $errstr));
    exit(1);
}

$name = stream_socket_get_name($server, false);

if ($name === false || $name === '') {
    fwrite(STDERR, "failed to determine bound address\n");
    exit(1);
}

fwrite(STDOUT, $name . "\n");
fflush(STDOUT);

$connection = @stream_socket_accept($server, 30);
@fclose($server);

if ($connection === false) {
    exit(1);
}

stream_context_set_options($connection, [
    'ssl' => [
        'local_cert' => $certFile,
        'local_pk' => $keyFile,
        'verify_peer' => false,
        'allow_self_signed' => true,
    ],
]);
stream_set_timeout($connection, 5);

if (@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER) !== true) {
    fwrite(STDERR, "TLS handshake failed\n");
    @fclose($connection);
    exit(1);
}

$request = '';

while (!str_contains($request, "\n")) {
    $chunk = @fread($connection, 8192);

    if ($chunk === false || $chunk === '') {
        break;
    }

    $request .= $chunk;
}

if ($request === '') {
    fwrite(STDERR, "client request was not received\n");
    @fclose($connection);
    exit(1);
}

@fwrite($connection, 'PAYLOAD');
@fflush($connection);
fwrite(STDOUT, "SENT\n");
fflush(STDOUT);

// Keep the connection open so the payload stays in the socket without EOF.
sleep(10);
@fclose($connection);
