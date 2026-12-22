<?php

declare(strict_types=1);

error_reporting(E_ALL);

require dirname(__DIR__, 4) . '/vendor/autoload.php';

use Renesans\MongoDb\Bson\Binary;
use Renesans\MongoDb\Bson\Decoder;
use Renesans\MongoDb\Internal\MessageCodec;
use Renesans\MongoDb\Internal\Scram;

$config = json_decode((string) ($argv[1] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
$cert = isset($config['cert']) && is_string($config['cert']) ? $config['cert'] : null;
$key = isset($config['key']) && is_string($config['key']) ? $config['key'] : null;
$expectedUsername = isset($config['username']) && is_string($config['username'])
    ? $config['username']
    : null;
$expectedPassword = isset($config['password']) && is_string($config['password'])
    ? $config['password']
    : '';
$logFile = isset($config['log_file']) && is_string($config['log_file']) ? $config['log_file'] : null;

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

$server = $context !== null
    ? @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context)
    : @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);

if ($server === false) {
    fwrite(STDERR, "Failed to bind fake MongoDB server: [$errno] $errstr\n");
    exit(1);
}

$name = stream_socket_get_name($server, false);

if (!is_string($name) || ($separator = strrpos($name, ':')) === false) {
    exit(1);
}

fwrite(STDOUT, substr($name, $separator + 1) . "\n");
fflush(STDOUT);

/**
 * @param resource $stream
 */
function mongoReadExact($stream, int $length): ?string
{
    $data = '';

    while (strlen($data) < $length) {
        $chunk = @fread($stream, max(1, $length - strlen($data)));

        if (!is_string($chunk) || $chunk === '') {
            return null;
        }

        $data .= $chunk;
    }

    return $data;
}

/**
 * @param resource $stream
 */
function mongoWriteAll($stream, string $data): bool
{
    $offset = 0;
    $length = strlen($data);

    while ($offset < $length) {
        $written = @fwrite($stream, substr($data, $offset));

        if ($written === false || $written === 0) {
            return false;
        }

        $offset += $written;
    }

    return true;
}

/**
 * @return array<string, string>
 */
function scramAttributes(string $message): array
{
    $attributes = [];

    foreach (explode(',', $message) as $part) {
        $separator = strpos($part, '=');

        if ($separator === false || $separator === 0) {
            continue;
        }

        $attributes[substr($part, 0, $separator)] = substr($part, $separator + 1);
    }

    return $attributes;
}

/**
 * @return array<string, mixed>
 */
function authFailure(): array
{
    return [
        'ok' => 0.0,
        'errmsg' => 'Authentication failed.',
        'code' => 18,
        'codeName' => 'AuthenticationFailed',
    ];
}

$codec = new MessageCodec();
$nextServerRequestId = 1;

for (;;) {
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

    $authenticated = $expectedUsername === null;
    $scram = null;

    while (true) {
        $header = mongoReadExact($client, 16);

        if ($header === null) {
            break;
        }

        $parts = unpack('Vlength/VrequestId/VresponseTo/VopCode', $header);

        if (!is_array($parts)) {
            break;
        }

        $length = (int) ($parts['length'] ?? 0);
        $requestId = (int) ($parts['requestId'] ?? 0);
        $opCode = (int) ($parts['opCode'] ?? 0);

        if ($length < 21 || $length > 67108864 || $opCode !== MessageCodec::OP_MSG) {
            break;
        }

        $body = mongoReadExact($client, $length - 16);

        if ($body === null) {
            break;
        }

        try {
            $document = Decoder::decodeDocumentAt($body, 5, strlen($body) - 5);
        } catch (Throwable) {
            break;
        }

        $commandName = 'unknown';

        foreach (['saslStart', 'saslContinue', 'ping', 'dropDatabase', 'hello', 'isMaster'] as $candidate) {
            if (array_key_exists($candidate, $document)) {
                $commandName = $candidate;
                break;
            }
        }

        if ($logFile !== null) {
            @file_put_contents($logFile, strtoupper($commandName) . "\n", FILE_APPEND);
        }

        $response = ['ok' => 0.0, 'errmsg' => 'Unsupported command', 'code' => 59, 'codeName' => 'CommandNotFound'];

        if ($commandName === 'saslStart') {
            $mechanism = $document['mechanism'] ?? null;
            $payload = $document['payload'] ?? null;

            if (
                $mechanism !== Scram::MECHANISM
                || !is_string($payload)
                || !str_starts_with($payload, 'n,,')
            ) {
                $response = authFailure();
            } else {
                $clientFirstBare = substr($payload, 3);
                $attributes = scramAttributes($clientFirstBare);
                $username = str_replace(['=3D', '=2C'], ['=', ','], $attributes['n'] ?? '');
                $clientNonce = $attributes['r'] ?? '';

                if (
                    $username !== ($expectedUsername ?? '')
                    || $clientNonce === ''
                    || str_contains($clientNonce, ',')
                ) {
                    $response = authFailure();
                } else {
                    $combinedNonce = $clientNonce . base64_encode(random_bytes(12));
                    $salt = random_bytes(16);
                    $iterations = 4096;
                    $serverFirst = 'r=' . $combinedNonce
                        . ',s=' . base64_encode($salt)
                        . ',i=' . $iterations;

                    $scram = [
                        'clientFirstBare' => $clientFirstBare,
                        'serverFirst' => $serverFirst,
                        'salt' => $salt,
                        'iterations' => $iterations,
                        'nonce' => $combinedNonce,
                        'username' => $username,
                    ];

                    $response = [
                        'conversationId' => 1,
                        'done' => false,
                        'payload' => new Binary($serverFirst),
                        'ok' => 1.0,
                    ];
                }
            }
        } elseif ($commandName === 'saslContinue') {
            $payload = $document['payload'] ?? null;
            $authFailed = true;

            if ($scram !== null && is_string($payload) && ($proofPos = strpos($payload, ',p=')) !== false) {
                $withoutProof = substr($payload, 0, $proofPos);
                $proofEncoded = substr($payload, $proofPos + 3);
                $proof = base64_decode($proofEncoded, true);
                $attributes = scramAttributes($withoutProof);

                if (
                    ($attributes['r'] ?? '') === $scram['nonce']
                    && is_string($proof)
                    && $scram['username'] === ($expectedUsername ?? '')
                ) {
                    $authMessage = $scram['clientFirstBare'] . ',' . $scram['serverFirst'] . ',' . $withoutProof;
                    $expectedProof = Scram::clientProof(
                        $expectedPassword,
                        $scram['salt'],
                        $scram['iterations'],
                        $authMessage,
                    );

                    if (hash_equals($expectedProof, $proof)) {
                        $authFailed = false;
                        $authenticated = true;
                        $serverSignature = Scram::expectedServerSignature(
                            $expectedPassword,
                            $scram['salt'],
                            $scram['iterations'],
                            $authMessage,
                        );
                        $response = [
                            'conversationId' => 1,
                            'done' => true,
                            'payload' => new Binary('v=' . base64_encode($serverSignature)),
                            'ok' => 1.0,
                        ];
                    }
                }
            }

            if ($authFailed) {
                $response = authFailure();
            }
        } elseif (in_array($commandName, ['ping', 'dropDatabase', 'hello', 'isMaster'], true)) {
            if (!$authenticated) {
                $response = [
                    'ok' => 0.0,
                    'errmsg' => 'command ping requires authentication',
                    'code' => 13,
                    'codeName' => 'Unauthorized',
                ];
            } else {
                $response = ['ok' => 1.0];

                if ($commandName === 'hello' || $commandName === 'isMaster') {
                    $response['isWritablePrimary'] = true;
                    $response['maxWireVersion'] = 17;
                    $response['minWireVersion'] = 0;
                }
            }
        }

        $reply = $codec->encodeRequest($nextServerRequestId++, $response, $requestId);

        if (!mongoWriteAll($client, $reply)) {
            break;
        }
    }

    @fclose($client);
}
