<?php

declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/vendor/autoload.php';

use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameParser;
use Renesans\Http2\FrameType;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;

$certFile = $argv[1] ?? '';
$keyFile = $argv[2] ?? '';
$protocols = $argv[3] ?? 'h2,http/1.1';

if ($certFile === '' || $keyFile === '') {
    fwrite(STDERR, "cert and key paths are required\n");
    exit(1);
}

$ssl = [
    'local_cert' => $certFile,
    'local_pk' => $keyFile,
    'verify_peer' => false,
    'allow_self_signed' => true,
];

if ($protocols !== '') {
    $ssl['alpn_protocols'] = $protocols;
}

$context = stream_context_create(['ssl' => $ssl]);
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

function readExact(mixed $stream, int $length): string
{
    $data = '';

    while (strlen($data) < $length) {
        $chunk = @fread($stream, $length - strlen($data));

        if ($chunk === false || $chunk === '') {
            if (feof($stream)) {
                break;
            }

            usleep(1000);
            continue;
        }

        $data .= $chunk;
    }

    return $data;
}

function writeAll(mixed $stream, string $data): void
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

while (true) {
    $connection = @stream_socket_accept($server, 30);

    if ($connection === false) {
        continue;
    }

    stream_set_blocking($connection, true);
    stream_set_timeout($connection, 2);
    $meta = stream_get_meta_data($connection);
    $alpn = $meta['crypto']['alpn_protocol'] ?? null;

    if ($alpn === 'h2') {
        $preface = readExact($connection, 24);
        writeAll($connection, FrameCodec::encode(Frame::settings(), FrameCodec::DEFAULT_MAX_FRAME_SIZE));
        $parser = new FrameParser();
        $decoder = new HpackDecoder();
        $encoder = new HpackEncoder();
        $headers = [];
        $streamId = null;

        while (true) {
            $header = readExact($connection, 9);

            if (strlen($header) < 9) {
                break;
            }

            $length = (ord($header[0]) << 16) | (ord($header[1]) << 8) | ord($header[2]);
            $payload = $length > 0 ? readExact($connection, $length) : '';
            $frames = $parser->push($header . $payload);

            foreach ($frames as $frame) {
                if ($frame->is(FrameType::SETTINGS) && !$frame->hasFlag(Flags::ACK)) {
                    writeAll(
                        $connection,
                        FrameCodec::encode(Frame::settings('', true), FrameCodec::DEFAULT_MAX_FRAME_SIZE),
                    );
                    continue;
                }

                if ($frame->is(FrameType::HEADERS)) {
                    $streamId = $frame->streamId;
                    $block = $frame->payload;
                    $headers = $decoder->decode($block);

                    while (!$frame->hasFlag(Flags::END_HEADERS)) {
                        $nextHeader = readExact($connection, 9);
                        $nextLength = (ord($nextHeader[0]) << 16) | (ord($nextHeader[1]) << 8) | ord($nextHeader[2]);
                        $nextPayload = $nextLength > 0 ? readExact($connection, $nextLength) : '';
                        $nextFrames = $parser->push($nextHeader . $nextPayload);

                        foreach ($nextFrames as $nextFrame) {
                            $block .= $nextFrame->payload;
                            $frame = $nextFrame;
                        }
                    }

                    $headers = $decoder->decode($block);

                    break 2;
                }
            }
        }

        if ($streamId !== null) {
            $block = $encoder->encode([
                [':status', '200'],
                ['content-type', 'text/plain'],
                ['x-alpn', 'h2'],
            ]);
            $headersFrame = Frame::headers($streamId, $block, Flags::END_HEADERS);
            $dataFrame = Frame::data($streamId, 'tls-h2', true);
            writeAll(
                $connection,
                FrameCodec::encode($headersFrame, FrameCodec::DEFAULT_MAX_FRAME_SIZE)
                . FrameCodec::encode($dataFrame, FrameCodec::DEFAULT_MAX_FRAME_SIZE),
            );
        }
    } else {
        $request = '';

        while (!str_contains($request, "\r\n\r\n")) {
            $chunk = @fread($connection, 8192);

            if ($chunk === false || $chunk === '') {
                break;
            }

            $request .= $chunk;
        }

        if ($request !== '') {
            $body = 'tls-http1';
            writeAll(
                $connection,
                "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nX-Alpn: http/1.1\r\nContent-Length: "
                . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body,
            );
        }
    }

    @fclose($connection);
}

@fclose($server);
