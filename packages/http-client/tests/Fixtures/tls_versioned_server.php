<?php

declare(strict_types=1);

$certFile = $argv[1] ?? '';
$keyFile = $argv[2] ?? '';
$version = $argv[3] ?? '';

if ($certFile === '' || $keyFile === '' || $version === '') {
    fwrite(STDERR, "cert, key and version arguments are required\n");
    exit(1);
}

$method = match ($version) {
    '1.0' => STREAM_CRYPTO_METHOD_TLSv1_0_SERVER,
    '1.1' => STREAM_CRYPTO_METHOD_TLSv1_1_SERVER,
    '1.2' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER,
    '1.3' => STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
    default => null,
};

if ($method === null) {
    fwrite(STDERR, "unsupported TLS version\n");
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

$ssl = [
    'local_cert' => $certFile,
    'local_pk' => $keyFile,
    'verify_peer' => false,
    'allow_self_signed' => true,
    'ciphers' => 'DEFAULT:@SECLEVEL=0',
];

for (;;) {
    $connection = @stream_socket_accept($server, 30);

    if ($connection === false) {
        continue;
    }

    stream_context_set_options($connection, ['ssl' => $ssl]);
    stream_set_timeout($connection, 2);

    if (@stream_socket_enable_crypto($connection, true, $method) !== true) {
        @fclose($connection);
        continue;
    }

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
