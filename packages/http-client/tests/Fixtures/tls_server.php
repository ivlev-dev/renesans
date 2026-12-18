<?php

declare(strict_types=1);

$certFile = $argv[1] ?? '';
$keyFile = $argv[2] ?? '';

if ($certFile === '' || $keyFile === '') {
    fwrite(STDERR, "cert and key paths are required\n");
    exit(1);
}

$context = stream_context_create([
    'ssl' => [
        'local_cert' => $certFile,
        'local_pk' => $keyFile,
        'verify_peer' => false,
        'allow_self_signed' => true,
    ],
]);

$errno = 0;
$errstr = '';
$server = @stream_socket_server(
    'tls://127.0.0.1:0',
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context,
);

if ($server === false) {
    fwrite(STDERR, sprintf("failed to bind TLS server: [%d] %s\n", $errno, $errstr));
    exit(1);
}

$name = stream_socket_get_name($server, false);

if ($name === false || $name === '') {
    fwrite(STDERR, "failed to determine bound address\n");
    exit(1);
}

fwrite(STDOUT, $name . "\n");
fflush(STDOUT);

while (true) {
    $connection = @stream_socket_accept($server, 30);

    if ($connection === false) {
        usleep(10_000);
        continue;
    }

    stream_set_timeout($connection, 2);
    $request = '';

    while (!str_contains($request, "\r\n\r\n")) {
        $chunk = @fread($connection, 8192);

        if ($chunk === false || $chunk === '') {
            break;
        }

        $request .= $chunk;
    }

    if ($request !== '') {
        $body = 'tls-ok';
        @fwrite(
            $connection,
            "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: "
            . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body,
        );
    }

    @fclose($connection);
}

@fclose($server);
