<?php

declare(strict_types=1);

error_reporting(E_ALL);

$config = json_decode((string) ($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
$cert = (string) ($config['cert'] ?? '');
$key = (string) ($config['key'] ?? '');

$context = stream_context_create([
    'ssl' => [
        'local_cert' => $cert,
        'local_pk' => $key,
        'verify_peer' => false,
        'allow_self_signed' => true,
    ],
]);

$server = @stream_socket_server(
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
    exit(1);
}

$port = (int) substr($address, strrpos($address, ':') + 1);
fwrite(STDOUT, $port . "\n");
fflush(STDOUT);

$client = @stream_socket_accept($server, 5);
@fclose($server);

if ($client === false) {
    exit(0);
}

stream_set_blocking($client, true);

$method = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;

if (@stream_socket_enable_crypto($client, true, $method) !== true) {
    @fclose($client);
    exit(1);
}

$headers = '';

while (!str_contains($headers, "\r\n\r\n")) {
    $chunk = fread($client, 4096);

    if ($chunk === false || $chunk === '') {
        @fclose($client);
        exit(1);
    }

    $headers .= $chunk;
}

if (preg_match('/^Sec-WebSocket-Key:\s*(.+)$/mi', $headers, $match) !== 1) {
    @fclose($client);
    exit(1);
}

$accept = base64_encode(sha1(trim($match[1]) . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
$response = "HTTP/1.1 101 Switching Protocols\r\n"
    . "Upgrade: websocket\r\n"
    . "Connection: Upgrade\r\n"
    . 'Sec-WebSocket-Accept: ' . $accept . "\r\n\r\n";
fwrite($client, $response);

$readExact = static function ($stream, int $length): ?string {
    $result = '';

    while (strlen($result) < $length) {
        $chunk = fread($stream, max(1, $length - strlen($result)));

        if ($chunk === false || $chunk === '') {
            return null;
        }

        $result .= $chunk;
    }

    return $result;
};

while (true) {
    $header = $readExact($client, 2);

    if ($header === null) {
        break;
    }

    $b0 = ord($header[0]);
    $b1 = ord($header[1]);
    $opcode = $b0 & 0x0F;
    $masked = ($b1 & 0x80) !== 0;
    $length = $b1 & 0x7F;

    if ($length === 126) {
        $extended = $readExact($client, 2);

        if ($extended === null) {
            break;
        }

        $unpackedLength = unpack('n', $extended);

        if ($unpackedLength === false) {
            break;
        }

        $length = $unpackedLength[1];
    } elseif ($length === 127) {
        $extended = $readExact($client, 8);

        if ($extended === null) {
            break;
        }

        $parts = unpack('Nhi/Nlo', $extended);

        if ($parts === false) {
            break;
        }

        $length = $parts['hi'] * 4294967296 + $parts['lo'];
    }

    $maskKey = $masked ? $readExact($client, 4) : null;

    if ($masked && $maskKey === null) {
        break;
    }

    $payload = $length > 0 ? $readExact($client, $length) : '';

    if ($payload === null) {
        break;
    }

    if ($maskKey !== null) {
        $unmasked = '';

        for ($i = 0; $i < $length; $i++) {
            $unmasked .= $payload[$i] ^ $maskKey[$i & 3];
        }

        $payload = $unmasked;
    }

    if ($opcode === 0x8) {
        fwrite($client, pack('CC', 0x88, strlen($payload)) . $payload);
        break;
    }

    if ($opcode === 0x9) {
        fwrite($client, pack('CC', 0x8A, strlen($payload)) . $payload);
        continue;
    }

    if ($opcode === 0x1 || $opcode === 0x2) {
        $len = strlen($payload);

        if ($len <= 125) {
            $frame = chr(0x80 | $opcode) . chr($len);
        } elseif ($len <= 0xFFFF) {
            $frame = chr(0x80 | $opcode) . chr(126) . pack('n', $len);
        } else {
            $frame = chr(0x80 | $opcode) . chr(127) . pack('NN', ($len >> 32) & 0xFFFFFFFF, $len & 0xFFFFFFFF);
        }

        fwrite($client, $frame . $payload);
    }
}

@fclose($client);
