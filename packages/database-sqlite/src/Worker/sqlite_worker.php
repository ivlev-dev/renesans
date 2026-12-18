<?php

declare(strict_types=1);

use Renesans\Database\Sqlite\Internal\Protocol;

require_once __DIR__ . '/../Internal/Protocol.php';

/**
 * @param array<string, mixed> $response
 */
function writeResponse(array $response): void
{
    Protocol::writeBlocking(\STDOUT, $response);
}

function bindParameter(\SQLite3Stmt $statement, int $position, mixed $value): void
{
    if ($value === null) {
        $statement->bindValue($position, null, SQLITE3_NULL);
        return;
    }

    if (\is_bool($value)) {
        $statement->bindValue($position, $value ? 1 : 0, SQLITE3_INTEGER);
        return;
    }

    if (\is_int($value)) {
        $statement->bindValue($position, $value, SQLITE3_INTEGER);
        return;
    }

    if (\is_float($value)) {
        $statement->bindValue($position, $value, SQLITE3_FLOAT);
        return;
    }

    if (\is_string($value)) {
        $statement->bindValue($position, $value, SQLITE3_TEXT);
        return;
    }

    throw new \InvalidArgumentException('Unsupported SQLite parameter type: ' . \get_debug_type($value));
}

/**
 * @param array<int|string, mixed> $params
 * @param array<string, \SQLite3Stmt> $cache
 * @return array<string, mixed>
 */
function executeQuery(\SQLite3 $database, string $sql, array $params, array &$cache): array
{
    $statement = null;
    $result = null;
    $cacheKey = null;
    $fromCache = false;

    try {
        $first = ltrim($sql)[0] ?? '';

        if ($first !== '' && str_contains('SIDUW', strtoupper($first))) {
            $cacheKey = $sql;
        }

        if ($cacheKey !== null && isset($cache[$cacheKey])) {
            $statement = $cache[$cacheKey];
            $fromCache = true;
            $statement->reset();
        } else {
            $prepared = $database->prepare($sql);

            if (!$prepared instanceof \SQLite3Stmt) {
                throw new \RuntimeException('Failed to prepare SQLite statement');
            }

            $statement = $prepared;
        }

        foreach ($params as $index => $value) {
            bindParameter($statement, (int) $index + 1, $value);
        }

        $result = $statement->execute();
        if (!$result instanceof \SQLite3Result) {
            throw new \RuntimeException('Failed to execute SQLite statement');
        }
        $columnCount = $result->numColumns();

        if ($columnCount > 0) {
            $rows = [];

            while (true) {
                $row = $result->fetchArray(SQLITE3_ASSOC);

                if ($row === false) {
                    break;
                }

                $rows[] = $row;
            }

            $result->finalize();
            $result = null;
            $statement->reset();
            $response = [
                'ok' => true,
                'rows' => $rows,
                'affected' => 0,
                'lastInsertId' => null,
                'columns' => $columnCount,
            ];
        } else {
            $result->finalize();
            $result = null;
            $statement->reset();
            $response = [
                'ok' => true,
                'rows' => [],
                'affected' => $database->changes(),
                'lastInsertId' => (string) $database->lastInsertRowID(),
                'columns' => 0,
            ];
        }

        if ($cacheKey !== null) {
            if (!$fromCache) {
                $cache[$cacheKey] = $statement;

                if (count($cache) > 256) {
                    $oldKey = array_key_first($cache);

                    if ($oldKey !== $cacheKey) {
                        $old = $cache[$oldKey];
                        unset($cache[$oldKey]);
                        $old->close();
                    }
                }
            }

            $statement = null;
        } else {
            $statement->close();
            $statement = null;
        }

        return $response;
    } catch (\Throwable $error) {
        if ($result instanceof \SQLite3Result) {
            $result->finalize();
        }

        if ($fromCache && $cacheKey !== null) {
            unset($cache[$cacheKey]);
        }

        if ($statement !== null) {
            $statement->close();
        }

        return [
            'ok' => false,
            'code' => (int) $error->getCode(),
            'message' => $error->getMessage(),
        ];
    }
}

/**
 * @param array<string, mixed> $config
 */
function openDatabase(array $config): \SQLite3
{
    $path = \is_string($config['path'] ?? null) ? $config['path'] : ':memory:';
    $database = new \SQLite3($path);
    $database->enableExceptions(true);
    $busyTimeout = (int) ($config['busy_timeout'] ?? 5000);

    if ($busyTimeout > 0) {
        $database->busyTimeout($busyTimeout);
    }

    $journalMode = $config['journal_mode'] ?? null;

    if (\is_string($journalMode) && $journalMode !== '') {
        $normalized = \strtoupper($journalMode);
        $allowed = ['DELETE', 'TRUNCATE', 'PERSIST', 'MEMORY', 'WAL', 'OFF'];

        if (!\in_array($normalized, $allowed, true)) {
            throw new \InvalidArgumentException('Unsupported SQLite journal_mode: ' . $journalMode);
        }

        $database->exec('PRAGMA journal_mode = ' . $normalized);
    }

    $foreignKeys = (bool) ($config['foreign_keys'] ?? true);
    $database->exec('PRAGMA foreign_keys = ' . ($foreignKeys ? 'ON' : 'OFF'));

    $synchronous = $config['synchronous'] ?? null;

    if (\is_string($synchronous) && $synchronous !== '') {
        $normalized = \strtoupper($synchronous);
        $allowed = ['OFF', 'NORMAL', 'FULL', 'EXTRA', '0', '1', '2', '3'];

        if (!\in_array($normalized, $allowed, true)) {
            throw new \InvalidArgumentException('Unsupported SQLite synchronous mode: ' . $synchronous);
        }

        $database->exec('PRAGMA synchronous = ' . $normalized);
    }

    return $database;
}

$encodedConfig = $argv[1] ?? '';
$decodedConfig = $encodedConfig !== ''
    ? \json_decode((string) \base64_decode($encodedConfig, true), true)
    : [];

if (!\is_array($decodedConfig)) {
    \fwrite(\STDERR, "Invalid SQLite worker configuration\n");
    exit(1);
}

try {
    $database = openDatabase($decodedConfig);
} catch (\Throwable $error) {
    \fwrite(\STDERR, $error->getMessage() . "\n");
    exit(1);
}

$statementCache = [];

try {
    while (true) {
        try {
            $request = Protocol::readBlocking(\STDIN);
        } catch (\Throwable $error) {
            \fwrite(\STDERR, $error->getMessage() . "\n");
            break;
        }

        if ($request === null) {
            break;
        }

        $id = (int) ($request['id'] ?? 0);
        $operation = $request['op'] ?? '';

        if ($operation === 'close') {
            break;
        }

        if ($operation !== 'query') {
            writeResponse([
                'id' => $id,
                'ok' => false,
                'code' => 0,
                'message' => 'Unknown SQLite worker operation: ' . (string) $operation,
            ]);
            continue;
        }

        $sql = $request['sql'] ?? null;

        if (!\is_string($sql)) {
            writeResponse([
                'id' => $id,
                'ok' => false,
                'code' => 0,
                'message' => 'SQLite query must be a string',
            ]);
            continue;
        }

        $params = $request['params'] ?? [];

        if (!\is_array($params)) {
            writeResponse([
                'id' => $id,
                'ok' => false,
                'code' => 0,
                'message' => 'SQLite query parameters must be an array',
            ]);
            continue;
        }

        $response = executeQuery($database, $sql, $params, $statementCache);
        $response['id'] = $id;
        writeResponse($response);
    }
} finally {
    foreach ($statementCache as $statement) {
        $statement->close();
    }

    $database->close();
}
