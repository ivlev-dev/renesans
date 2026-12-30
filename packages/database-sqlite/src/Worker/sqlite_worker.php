<?php

declare(strict_types=1);

use Renesans\Database\Sqlite\Internal\Protocol;
use Renesans\Database\Sqlite\Internal\ProtocolException;

require_once __DIR__ . '/../Internal/Protocol.php';
require_once __DIR__ . '/../Internal/ProtocolException.php';

function quietFopen(string $path, string $mode): mixed
{
    set_error_handler(static function (): bool {
        return true;
    });

    try {
        return fopen($path, $mode);
    } finally {
        restore_error_handler();
    }
}

function quietChmod(string $path, int $mode): bool
{
    set_error_handler(static function (): bool {
        return true;
    });

    try {
        return chmod($path, $mode);
    } finally {
        restore_error_handler();
    }
}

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
 * @return list<string>
 */
function splitSqlStatements(string $sql): array
{
    $statements = [];
    $length = strlen($sql);
    $current = '';
    $index = 0;
    $quoting = null;

    while ($index < $length) {
        $char = $sql[$index];

        if ($quoting !== null) {
            $current .= $char;

            if ($char === $quoting) {
                if ($index + 1 < $length && $sql[$index + 1] === $quoting) {
                    $current .= $sql[$index + 1];
                    $index += 2;
                    continue;
                }

                $quoting = null;
            } elseif ($char === '\\' && $quoting === "'" && $index + 1 < $length) {
                $current .= $sql[$index + 1];
                $index += 2;
                continue;
            }

            $index++;
            continue;
        }

        if ($char === "'" || $char === '"' || $char === '`') {
            $quoting = $char;
            $current .= $char;
            $index++;
            continue;
        }

        if ($char === '-' && $index + 1 < $length && $sql[$index + 1] === '-') {
            $end = strpos($sql, "\n", $index);
            $end = $end === false ? $length : $end + 1;
            $current .= substr($sql, $index, $end - $index);
            $index = $end;
            continue;
        }

        if ($char === '/' && $index + 1 < $length && $sql[$index + 1] === '*') {
            $end = strpos($sql, '*/', $index + 2);
            $end = $end === false ? $length : $end + 2;
            $current .= substr($sql, $index, $end - $index);
            $index = $end;
            continue;
        }

        if ($char === ';') {
            $trimmed = trim($current);

            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }

            $current = '';
            $index++;
            continue;
        }

        $current .= $char;
        $index++;
    }

    $trimmed = trim($current);

    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }

    return $statements;
}

function isRowReturningSql(string $sql): bool
{
    $normalized = strtolower(ltrim($sql));

    foreach (['select', 'with', 'explain', 'pragma'] as $keyword) {
        if (preg_match('/^' . $keyword . '\b/', $normalized) === 1) {
            return true;
        }
    }

    return false;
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
        if (str_contains($sql, ';')) {
            $statements = splitSqlStatements($sql);

            if (count($statements) > 1) {
                if ($params !== []) {
                    throw new \RuntimeException('SQLite multiple SQL statements with parameters are not supported');
                }

                if (isRowReturningSql($statements[0])) {
                    throw new \RuntimeException('SQLite multiple SQL statements are not supported for row-returning queries');
                }

                $database->exec($sql);

                return [
                    'ok' => true,
                    'rows' => [],
                    'affected' => $database->changes(),
                    'lastInsertId' => (string) $database->lastInsertRowID(),
                    'columns' => 0,
                ];
            }
        }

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
            $resultSize = 0;
            $columnKeys = [];
            $seenKeys = [];
            $hasDuplicates = false;

            for ($columnIndex = 0; $columnIndex < $columnCount; $columnIndex++) {
                $name = $result->columnName($columnIndex);
                $key = $name;

                if (isset($seenKeys[$key])) {
                    $suffix = 2;

                    do {
                        $key = $name . '__' . $suffix;
                        $suffix++;
                    } while (isset($seenKeys[$key]));

                    $hasDuplicates = true;
                }

                $seenKeys[$key] = true;
                $columnKeys[$columnIndex] = $key;
            }

            while (true) {
                if (!$hasDuplicates) {
                    $associative = $result->fetchArray(SQLITE3_ASSOC);

                    if ($associative === false) {
                        break;
                    }
                } else {
                    $numeric = $result->fetchArray(SQLITE3_NUM);

                    if ($numeric === false) {
                        break;
                    }

                    $associative = [];

                    foreach ($columnKeys as $columnIndex => $key) {
                        $associative[$key] = $numeric[$columnIndex] ?? null;
                    }
                }

                foreach ($associative as $key => $value) {
                    $resultSize += strlen((string) $key) + 8;

                    if (is_string($value)) {
                        $resultSize += strlen($value);
                    } elseif (is_int($value) || is_float($value)) {
                        $resultSize += 16;
                    }
                }

                if ($resultSize > Protocol::MAX_FRAME_SIZE - 4096) {
                    throw new \RuntimeException('SQLite result exceeds maximum frame size');
                }

                $rows[] = $associative;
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

    if ($path === '') {
        $path = ':memory:';
    }

    if ($path !== ':memory:') {
        if (str_contains($path, "\0")) {
            throw new \InvalidArgumentException('SQLite database path contains a null byte');
        }

        if (is_link($path)) {
            throw new \InvalidArgumentException('SQLite database path must not be a symbolic link');
        }

        $directory = realpath(dirname($path));

        if ($directory === false || !is_dir($directory)) {
            throw new \InvalidArgumentException('SQLite database directory does not exist');
        }

        $canonical = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . basename($path);

        if (is_link($canonical)) {
            throw new \InvalidArgumentException('SQLite database path must not be a symbolic link');
        }

        if (!file_exists($canonical)) {
            $handle = quietFopen($canonical, 'x');

            if ($handle === false && !file_exists($canonical)) {
                throw new \RuntimeException('Unable to create SQLite database file');
            }

            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        quietChmod($canonical, 0600);
        $path = $canonical;
    }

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

    $foreignKeys = $config['foreign_keys'] ?? true;

    if (!\is_bool($foreignKeys)) {
        throw new \InvalidArgumentException('SQLite foreign_keys option must be a boolean');
    }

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

        try {
            writeResponse($response);
        } catch (ProtocolException $error) {
            writeResponse([
                'id' => $id,
                'ok' => false,
                'code' => 0,
                'message' => $error->getMessage(),
            ]);
        }
    }
} finally {
    foreach ($statementCache as $statement) {
        $statement->close();
    }

    $database->close();
}
