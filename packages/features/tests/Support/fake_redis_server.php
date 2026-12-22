<?php

declare(strict_types=1);

// Minimal RESP2 server for deterministic RedisFeatureStore unit tests.

$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

if ($server === false) {
    fwrite(STDERR, "Failed to bind fake Redis server: [{$errno}] {$errstr}\n");
    exit(1);
}

$address = stream_socket_get_name($server, false);

if (!is_string($address)) {
    fwrite(STDERR, "Failed to resolve fake Redis server address\n");
    exit(1);
}

$separator = strrpos($address, ':');

if ($separator === false) {
    fwrite(STDERR, "Unexpected fake Redis server address: {$address}\n");
    exit(1);
}

fwrite(STDOUT, substr($address, $separator + 1) . "\n");
fflush(STDOUT);

stream_set_blocking($server, false);

/** @var array<int, resource> $clients */
$clients = [];
/** @var array<int, string> $buffers */
$buffers = [];
/** @var array<string, string> $store */
$store = [];
/** @var array<string, float> $expiries */
$expiries = [];

/**
 * @return string
 */
function featuresFakeBulk(?string $value): string
{
    if ($value === null) {
        return "$-1\r\n";
    }

    return '$' . strlen($value) . "\r\n" . $value . "\r\n";
}

/**
 * @param list<string> $values
 */
function featuresFakeBulkArray(array $values): string
{
    $out = '*' . count($values) . "\r\n";

    foreach ($values as $value) {
        $out .= featuresFakeBulk($value);
    }

    return $out;
}

/**
 * @param array<string, string> $store
 * @param array<string, float> $expiries
 */
function featuresFakeGet(array &$store, array &$expiries, string $key): ?string
{
    if (isset($expiries[$key]) && $expiries[$key] <= microtime(true)) {
        unset($store[$key], $expiries[$key]);
    }

    return $store[$key] ?? null;
}

/**
 * @param string $buffer
 * @return list<string>|null
 */
function featuresFakeParseCommand(string &$buffer): ?array
{
    if ($buffer === '' || $buffer[0] !== '*') {
        return null;
    }

    $lineEnd = strpos($buffer, "\r\n");

    if ($lineEnd === false) {
        return null;
    }

    $count = (int) substr($buffer, 1, $lineEnd - 1);

    if ($count < 1) {
        return null;
    }

    $offset = $lineEnd + 2;
    $args = [];

    for ($index = 0; $index < $count; $index++) {
        if (!isset($buffer[$offset]) || $buffer[$offset] !== '$') {
            return null;
        }

        $lengthEnd = strpos($buffer, "\r\n", $offset);

        if ($lengthEnd === false) {
            return null;
        }

        $length = (int) substr($buffer, $offset + 1, $lengthEnd - $offset - 1);
        $start = $lengthEnd + 2;

        if (strlen($buffer) < $start + $length + 2) {
            return null;
        }

        $args[] = substr($buffer, $start, $length);
        $offset = $start + $length + 2;
    }

    $buffer = substr($buffer, $offset);

    return $args;
}

/**
 * @param string $pattern
 * @param string $value
 */
function featuresFakeMatchPattern(string $pattern, string $value): bool
{
    return fnmatch($pattern, $value);
}

/**
 * @param list<string> $args
 * @param array<string, string> $store
 * @param array<string, float> $expiries
 */
function featuresFakeDispatch(array $args, array &$store, array &$expiries): string
{
    $command = strtoupper($args[0]);
    $name = $args[1] ?? '';

    switch ($command) {
        case 'HELLO':
            return "-ERR unknown command 'HELLO'\r\n";
        case 'AUTH':
        case 'SELECT':
        case 'CLIENT':
            return "+OK\r\n";
        case 'PING':
            return "+PONG\r\n";
        case 'FLUSHALL':
            $store = [];
            $expiries = [];

            return "+OK\r\n";
        case 'SET':
            if (!isset($args[1], $args[2])) {
                return "-ERR wrong number of arguments for 'set'\r\n";
            }

            $store[$args[1]] = $args[2];
            unset($expiries[$args[1]]);

            for ($index = 3; $index < count($args); $index++) {
                $option = strtoupper($args[$index]);

                if (($option === 'EX' || $option === 'PX') && isset($args[$index + 1])) {
                    $ttl = (float) $args[$index + 1];
                    $expiries[$args[1]] = microtime(true) + ($option === 'EX' ? $ttl : $ttl / 1000.0);
                    $index++;
                }
            }

            return "+OK\r\n";
        case 'GET':
            return featuresFakeBulk(featuresFakeGet($store, $expiries, $name));
        case 'DEL':
            $removed = 0;

            for ($index = 1; $index < count($args); $index++) {
                featuresFakeGet($store, $expiries, $args[$index]);

                if (array_key_exists($args[$index], $store)) {
                    unset($store[$args[$index]], $expiries[$args[$index]]);
                    $removed++;
                }
            }

            return ':' . $removed . "\r\n";
        case 'TTL':
            featuresFakeGet($store, $expiries, $name);

            if (!array_key_exists($name, $store)) {
                return ":-2\r\n";
            }

            if (!isset($expiries[$name])) {
                return ":-1\r\n";
            }

            return ':' . max(0, (int) ceil($expiries[$name] - microtime(true))) . "\r\n";
        case 'KEYS':
        case 'SCAN':
            $pattern = '*';
            $cursor = '0';

            if ($command === 'KEYS') {
                $pattern = $args[1] ?? '*';
            } else {
                $cursor = $args[1] ?? '0';

                for ($index = 2; $index < count($args); $index++) {
                    if (strtoupper($args[$index]) === 'MATCH' && isset($args[$index + 1])) {
                        $pattern = $args[$index + 1];
                        $index++;
                    }
                }
            }

            $matched = [];

            foreach (array_keys($store) as $key) {
                featuresFakeGet($store, $expiries, $key);

                if (array_key_exists($key, $store) && featuresFakeMatchPattern($pattern, $key)) {
                    $matched[] = $key;
                }
            }

            if ($command === 'KEYS') {
                return featuresFakeBulkArray($matched);
            }

            return "*2\r\n" . featuresFakeBulk('0') . featuresFakeBulkArray($matched);
        default:
            return "-ERR unknown command '" . $args[0] . "'\r\n";
    }
}

for (;;) {
    $read = [$server];

    foreach ($clients as $client) {
        $read[] = $client;
    }

    $write = null;
    $except = null;

    $changed = @stream_select($read, $write, $except, 1, 0);

    if ($changed === false) {
        continue;
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $client = @stream_socket_accept($server, 0);

            if ($client !== false) {
                stream_set_blocking($client, false);
                $id = get_resource_id($client);
                $clients[$id] = $client;
                $buffers[$id] = '';
            }

            continue;
        }

        $id = get_resource_id($stream);
        $chunk = @fread($stream, 65536);

        if ($chunk === false || ($chunk === '' && feof($stream))) {
            @fclose($stream);
            unset($clients[$id], $buffers[$id]);
            continue;
        }

        $buffers[$id] = ($buffers[$id] ?? '') . $chunk;

        while (true) {
            $command = featuresFakeParseCommand($buffers[$id]);

            if ($command === null) {
                break;
            }

            $reply = featuresFakeDispatch($command, $store, $expiries);
            @fwrite($stream, $reply);
        }
    }
}
