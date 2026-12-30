<?php

declare(strict_types=1);

$port = 9000;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--port=')) {
        $port = max(1, (int) substr($arg, 7));
    }
}

$server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);

if ($server === false) {
    fwrite(STDERR, "Failed to bind stream server: {$errstr}\n");
    exit(1);
}

stream_set_blocking($server, true);
echo "READY\n";
fflush(STDOUT);

$chunkSize = 16384;
$chunks = 128;

while (true) {
    $client = @stream_socket_accept($server, 30);

    if ($client === false) {
        break;
    }

    stream_set_blocking($client, true);
    stream_set_timeout($client, 5);

    $request = '';
    while (!str_contains($request, "\r\n\r\n")) {
        $data = fread($client, 8192);

        if ($data === false || $data === '') {
            break;
        }

        $request .= $data;
    }

    $head = "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n";

    if (fwrite($client, $head) !== strlen($head)) {
        fclose($client);
        continue;
    }

    $payload = str_repeat('x', $chunkSize);

    for ($i = 0; $i < $chunks; $i++) {
        $frame = dechex($chunkSize) . "\r\n" . $payload . "\r\n";
        $offset = 0;
        $length = strlen($frame);

        while ($offset < $length) {
            $written = fwrite($client, substr($frame, $offset));

            if ($written === false || $written === 0) {
                break 2;
            }

            $offset += $written;
        }
    }

    fwrite($client, "0\r\n\r\n");
    fclose($client);
}

fclose($server);
