<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Internal;

use Renesans\Database\Exception\ConnectionException;

final class Protocol
{
    public const PROTOCOL_VERSION = 196608;

    public const SSL_REQUEST_CODE = 80877103;

    public const MAX_MESSAGE_SIZE = 67108864;

    public static function startupMessage(string $user, string $database, string $applicationName = ''): string
    {
        $payload = \pack('N', self::PROTOCOL_VERSION);
        $payload .= "user\0" . $user . "\0";
        $payload .= "database\0" . $database . "\0";
        $payload .= "client_encoding\0UTF8\0";

        if ($applicationName !== '') {
            $payload .= "application_name\0" . $applicationName . "\0";
        }

        $payload .= "\0";

        return \pack('N', \strlen($payload) + 4) . $payload;
    }

    public static function buildMessage(string $type, string $payload): string
    {
        if (\strlen($type) !== 1) {
            throw new \InvalidArgumentException('Message type must be a single byte');
        }

        return $type . \pack('N', \strlen($payload) + 4) . $payload;
    }

    public static function query(string $sql): string
    {
        return self::buildMessage('Q', $sql . "\0");
    }

    public static function password(string $password): string
    {
        return self::buildMessage('p', $password . "\0");
    }

    public static function saslInitialResponse(string $mechanism, string $initialResponse): string
    {
        return self::buildMessage(
            'p',
            $mechanism . "\0" . \pack('N', \strlen($initialResponse)) . $initialResponse,
        );
    }

    public static function saslResponse(string $response): string
    {
        return self::buildMessage('p', $response);
    }

    public static function sslRequest(): string
    {
        return \pack('N', 8) . \pack('N', self::SSL_REQUEST_CODE);
    }

    public static function parse(string $sql, string $statementName = ''): string
    {
        return self::buildMessage('P', $statementName . "\0" . $sql . "\0" . \pack('n', 0));
    }

    /**
     * @param list<?string> $encodedParams
     */
    public static function bind(
        array $encodedParams,
        string $portal = '',
        string $statementName = '',
    ): string {
        $payload = $portal . "\0" . $statementName . "\0" . \pack('n', 0) . \pack('n', \count($encodedParams));

        foreach ($encodedParams as $param) {
            if ($param === null) {
                $payload .= \pack('N', 0xFFFFFFFF);
                continue;
            }

            $payload .= \pack('N', \strlen($param)) . $param;
        }

        $payload .= \pack('n', 0);

        return self::buildMessage('B', $payload);
    }

    public static function closeStatement(string $statementName): string
    {
        if ($statementName === '') {
            throw new \InvalidArgumentException('Statement name must not be empty');
        }

        return self::buildMessage('C', 'S' . $statementName . "\0");
    }

    public static function describePortal(): string
    {
        return self::buildMessage('D', "P\0");
    }

    public static function execute(): string
    {
        return self::buildMessage('E', "\0" . \pack('N', 0));
    }

    public static function sync(): string
    {
        return self::buildMessage('S', '');
    }

    public static function terminate(): string
    {
        return self::buildMessage('X', '');
    }

    /**
     * @return array{type: string, length: int}
     */
    public static function parseHeader(string $header): array
    {
        if (\strlen($header) !== 5) {
            throw new ConnectionException('Malformed PostgreSQL message header');
        }

        $length = \unpack('Nlen', $header, 1);

        if ($length === false) {
            throw new ConnectionException('Malformed PostgreSQL message header');
        }

        $size = $length['len'];

        if ($size < 4 || $size > self::MAX_MESSAGE_SIZE) {
            throw new ConnectionException('Invalid PostgreSQL message length: ' . $size);
        }

        return ['type' => $header[0], 'length' => $size];
    }

    /**
     * @return array<string, string>
     */
    public static function parseErrorResponse(string $payload): array
    {
        $fields = [];
        $offset = 0;
        $length = \strlen($payload);

        while ($offset < $length) {
            $code = $payload[$offset];
            $offset++;

            if ($code === "\0") {
                break;
            }

            $value = self::readCString($payload, $offset);
            $fields[$code] = $value;
        }

        return $fields;
    }

    /**
     * @return list<array{name: string, typeOid: int, format: int}>
     */
    public static function parseRowDescription(string $payload): array
    {
        $offset = 0;
        $count = self::readInt16($payload, $offset);
        $fields = [];

        for ($i = 0; $i < $count; $i++) {
            $name = self::readCString($payload, $offset);
            self::skip($payload, $offset, 4);
            self::skip($payload, $offset, 2);
            $typeOid = self::readInt32($payload, $offset);
            self::skip($payload, $offset, 2);
            self::skip($payload, $offset, 4);
            $format = self::readInt16($payload, $offset);
            $fields[] = ['name' => $name, 'typeOid' => $typeOid, 'format' => $format];
        }

        return $fields;
    }

    /**
     * @return list<?string>
     */
    public static function parseDataRow(string $payload): array
    {
        $offset = 0;
        $count = self::readInt16($payload, $offset);
        $values = [];
        $length = \strlen($payload);

        for ($i = 0; $i < $count; $i++) {
            $size = self::readUint32($payload, $offset);

            if ($size === 0xFFFFFFFF) {
                $values[] = null;
                continue;
            }

            if ($size > $length - $offset) {
                throw new ConnectionException('Malformed DataRow message');
            }

            $values[] = \substr($payload, $offset, $size);
            $offset += $size;
        }

        return $values;
    }

    public static function parseCommandComplete(string $payload): string
    {
        $offset = 0;

        return self::readCString($payload, $offset);
    }

    public static function parseReadyForQuery(string $payload): string
    {
        if ($payload === '') {
            throw new ConnectionException('Malformed ReadyForQuery message');
        }

        return $payload[0];
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function parseParameterStatus(string $payload): array
    {
        $offset = 0;
        $name = self::readCString($payload, $offset);
        $value = self::readCString($payload, $offset);

        return [$name, $value];
    }

    /**
     * @return array{pid: int, secret: int}
     */
    public static function parseBackendKeyData(string $payload): array
    {
        $offset = 0;

        return [
            'pid' => self::readInt32($payload, $offset),
            'secret' => self::readInt32($payload, $offset),
        ];
    }

    /**
     * @return array{code: int, data: string}
     */
    public static function parseAuthentication(string $payload): array
    {
        $offset = 0;
        $code = self::readInt32($payload, $offset);
        $data = \substr($payload, $offset);

        return ['code' => $code, 'data' => $data];
    }

    private static function readInt16(string $data, int &$offset): int
    {
        self::assertAvailable($data, $offset, 2);
        $value = \unpack('nvalue', $data, $offset);

        if ($value === false) {
            throw new ConnectionException('Malformed PostgreSQL message');
        }

        $offset += 2;

        return $value['value'];
    }

    private static function readInt32(string $data, int &$offset): int
    {
        return self::readUint32($data, $offset);
    }

    private static function readUint32(string $data, int &$offset): int
    {
        self::assertAvailable($data, $offset, 4);
        $value = \unpack('Nvalue', $data, $offset);

        if ($value === false) {
            throw new ConnectionException('Malformed PostgreSQL message');
        }

        $offset += 4;

        return $value['value'];
    }

    private static function readCString(string $data, int &$offset): string
    {
        $position = \strpos($data, "\0", $offset);

        if ($position === false) {
            throw new ConnectionException('Malformed PostgreSQL message: unterminated string');
        }

        $value = \substr($data, $offset, $position - $offset);
        $offset = $position + 1;

        return $value;
    }

    private static function skip(string $data, int &$offset, int $length): void
    {
        self::assertAvailable($data, $offset, $length);
        $offset += $length;
    }

    private static function assertAvailable(string $data, int $offset, int $length): void
    {
        if ($offset < 0 || $length < 0 || $offset + $length > \strlen($data)) {
            throw new ConnectionException('Malformed PostgreSQL message: unexpected end of payload');
        }
    }
}
