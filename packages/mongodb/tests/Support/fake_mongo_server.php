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
$delayMs = isset($config['delay_ms']) && is_numeric($config['delay_ms']) ? (float) $config['delay_ms'] : 0.0;
$failUpdateZero = isset($config['fail_update_zero']) && $config['fail_update_zero'] === true;
$collections = [];
if (isset($config['documents']) && is_array($config['documents'])) {
    foreach ($config['documents'] as $collectionName => $documents) {
        $collections[(string) $collectionName] = is_array($documents) ? array_values($documents) : [];
    }
}
$findBatches = [];
if (isset($config['find_batches']) && is_array($config['find_batches'])) {
    foreach ($config['find_batches'] as $collectionName => $batches) {
        $findBatches[(string) $collectionName] = is_array($batches) ? array_values($batches) : [];
    }
}
$cursorQueues = [];
$nextCursorId = 1000;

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

/**
 * @param array<array-key, mixed> $document
 */
function mongoMatches(array $document, mixed $filter): bool
{
    if ($filter instanceof \stdClass) {
        $filter = get_object_vars($filter);
    }

    if (!is_array($filter) || $filter === []) {
        return true;
    }

    foreach ($filter as $field => $condition) {
        if ($field === '$and' && is_array($condition)) {
            foreach ($condition as $branch) {
                if (!mongoMatches($document, $branch)) {
                    return false;
                }
            }
            continue;
        }

        $value = $document[$field] ?? null;

        if ($condition instanceof \stdClass) {
            $condition = get_object_vars($condition);
        }

        if (is_array($condition) && array_keys($condition) !== [] && str_starts_with((string) array_key_first($condition), '$')) {
            foreach ($condition as $operator => $operand) {
                if ($operator === '$in' && is_array($operand)) {
                    if (!in_array($value, $operand, false)) {
                        return false;
                    }
                } elseif ($operator === '$eq') {
                    if ($value != $operand) {
                        return false;
                    }
                } elseif ($operator === '$ne') {
                    if ($value == $operand) {
                        return false;
                    }
                } elseif ($operator === '$gte') {
                    if (!($value >= $operand)) {
                        return false;
                    }
                } elseif ($operator === '$gt') {
                    if (!($value > $operand)) {
                        return false;
                    }
                } elseif ($operator === '$lte') {
                    if (!($value <= $operand)) {
                        return false;
                    }
                } elseif ($operator === '$lt') {
                    if (!($value < $operand)) {
                        return false;
                    }
                }
            }
            continue;
        }

        if ($value != $condition) {
            return false;
        }
    }

    return true;
}

/**
 * @param array<string, array<int, mixed>> $collections
 * @return list<array<array-key, mixed>>
 */
function mongoFindDocuments(array $collections, string $collection, mixed $filter): array
{
    $documents = $collections[$collection] ?? [];
    $result = [];

    foreach ($documents as $document) {
        if (is_array($document) && mongoMatches($document, $filter)) {
            $result[] = $document;
        }
    }

    return $result;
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

        foreach (['saslStart', 'saslContinue', 'ping', 'dropDatabase', 'hello', 'isMaster', 'find', 'getMore', 'killCursors', 'insert', 'update', 'delete', 'count'] as $candidate) {
            if (array_key_exists($candidate, $document)) {
                $commandName = $candidate;
                break;
            }
        }

        if ($logFile !== null) {
            @file_put_contents($logFile, strtoupper($commandName) . "\n", FILE_APPEND);
        }

        if ($delayMs > 0.0 && !in_array($commandName, ['saslStart', 'saslContinue'], true)) {
            usleep((int) round($delayMs * 1000));
        }

        $response = ['ok' => 0.0, 'errmsg' => 'Unsupported command', 'code' => 59, 'codeName' => 'CommandNotFound'];

        if ($commandName === 'saslStart') {
            $mechanism = $document['mechanism'] ?? null;
            $payload = $document['payload'] ?? null;

            if ($payload instanceof Binary) {
                $payload = $payload->data;
            }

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

            if ($payload instanceof Binary) {
                $payload = $payload->data;
            }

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
        } elseif (in_array($commandName, ['ping', 'dropDatabase', 'hello', 'isMaster', 'find', 'getMore', 'killCursors', 'insert', 'update', 'delete', 'count'], true)) {
            if (!$authenticated) {
                $response = [
                    'ok' => 0.0,
                    'errmsg' => 'command ping requires authentication',
                    'code' => 13,
                    'codeName' => 'Unauthorized',
                ];
            } elseif ($commandName === 'hello' || $commandName === 'isMaster') {
                $response = [
                    'ok' => 1.0,
                    'isWritablePrimary' => true,
                    'maxWireVersion' => 17,
                    'minWireVersion' => 0,
                ];
            } elseif ($commandName === 'dropDatabase') {
                $collections = [];
                $cursorQueues = [];
                $response = ['ok' => 1.0];
            } elseif ($commandName === 'find') {
                $collection = is_string($document['find'] ?? null) ? $document['find'] : '';
                $filter = $document['filter'] ?? [];

                if (isset($findBatches[$collection]) && $findBatches[$collection] !== []) {
                    $batches = $findBatches[$collection];
                    $findBatches[$collection] = [];
                    $first = array_shift($batches);
                    $cursorId = count($batches) > 0 ? ++$nextCursorId : 0;

                    if (count($batches) > 0) {
                        $cursorQueues[$cursorId] = $batches;
                    }

                    $response = [
                        'ok' => 1.0,
                        'cursor' => [
                            'id' => $cursorId,
                            'ns' => ((string) ($document['$db'] ?? 'test')) . '.' . $collection,
                            'firstBatch' => is_array($first) ? array_values($first) : [],
                        ],
                    ];
                } else {
                    $response = [
                        'ok' => 1.0,
                        'cursor' => [
                            'id' => 0,
                            'ns' => ((string) ($document['$db'] ?? 'test')) . '.' . $collection,
                            'firstBatch' => mongoFindDocuments($collections, $collection, $filter),
                        ],
                    ];
                }
            } elseif ($commandName === 'getMore') {
                $rawCursorId = $document['getMore'] ?? 0;
                $cursorId = is_int($rawCursorId) ? $rawCursorId : (int) $rawCursorId;
                $collection = is_string($document['collection'] ?? null) ? $document['collection'] : '';
                $batches = $cursorQueues[$cursorId] ?? [];
                $next = array_shift($batches);

                if (count($batches) > 0) {
                    $cursorQueues[$cursorId] = $batches;
                    $nextId = $cursorId;
                } else {
                    unset($cursorQueues[$cursorId]);
                    $nextId = 0;
                }

                $response = [
                    'ok' => 1.0,
                    'cursor' => [
                        'id' => $nextId,
                        'ns' => ((string) ($document['$db'] ?? 'test')) . '.' . $collection,
                        'nextBatch' => is_array($next) ? array_values($next) : [],
                    ],
                ];
            } elseif ($commandName === 'killCursors') {
                $response = ['ok' => 1.0, 'cursorsKilled' => [], 'cursorsNotFound' => [], 'cursorsAlive' => [], 'cursorsUnknown' => []];
            } elseif ($commandName === 'insert') {
                $collection = is_string($document['insert'] ?? null) ? $document['insert'] : '';
                $documents = is_array($document['documents'] ?? null) ? $document['documents'] : [];
                $collections[$collection] ??= [];

                foreach ($documents as $item) {
                    if (is_array($item)) {
                        $collections[$collection][] = $item;
                    }
                }

                $response = ['ok' => 1.0, 'n' => count($documents)];
            } elseif ($commandName === 'update') {
                $collection = is_string($document['update'] ?? null) ? $document['update'] : '';
                $updates = is_array($document['updates'] ?? null) ? $document['updates'] : [];
                $matched = 0;
                $modified = 0;

                foreach ($updates as $statement) {
                    if (!is_array($statement)) {
                        continue;
                    }

                    $query = $statement['q'] ?? [];
                    $update = $statement['u'] ?? [];

                    foreach ($collections[$collection] ?? [] as $index => $item) {
                        if (!is_array($item) || !mongoMatches($item, $query)) {
                            continue;
                        }

                        $matched++;

                        if (is_array($update) && isset($update['$set']) && is_array($update['$set'])) {
                            $changed = false;
                            foreach ($update['$set'] as $field => $value) {
                                if (($item[$field] ?? null) !== $value) {
                                    $changed = true;
                                    $item[$field] = $value;
                                }
                            }
                            if ($changed) {
                                $modified++;
                                $collections[$collection][$index] = $item;
                            }
                        }
                    }
                }

                if ($failUpdateZero) {
                    $matched = 0;
                    $modified = 0;
                }

                $response = ['ok' => 1.0, 'n' => $matched, 'nModified' => $modified];
            } elseif ($commandName === 'delete') {
                $collection = is_string($document['delete'] ?? null) ? $document['delete'] : '';
                $deletes = is_array($document['deletes'] ?? null) ? $document['deletes'] : [];
                $deleted = 0;

                foreach ($deletes as $statement) {
                    if (!is_array($statement)) {
                        continue;
                    }

                    $query = $statement['q'] ?? [];
                    $limit = (int) ($statement['limit'] ?? 0);
                    $removedInStatement = 0;
                    $remaining = [];

                    foreach ($collections[$collection] ?? [] as $item) {
                        if (
                            is_array($item)
                            && mongoMatches($item, $query)
                            && ($limit === 0 || $removedInStatement < $limit)
                        ) {
                            $deleted++;
                            $removedInStatement++;
                            continue;
                        }

                        $remaining[] = $item;
                    }

                    $collections[$collection] = $remaining;
                }

                $response = ['ok' => 1.0, 'n' => $deleted];
            } elseif ($commandName === 'count') {
                $collection = is_string($document['count'] ?? null) ? $document['count'] : '';
                $query = $document['query'] ?? [];
                $response = ['ok' => 1.0, 'n' => count(mongoFindDocuments($collections, $collection, $query))];
            } else {
                $response = ['ok' => 1.0];
            }
        }

        $reply = $codec->encodeRequest($nextServerRequestId++, $response, $requestId);

        if (!mongoWriteAll($client, $reply)) {
            break;
        }
    }

    @fclose($client);
}
