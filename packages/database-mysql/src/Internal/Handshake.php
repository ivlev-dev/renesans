<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

final class Handshake
{
    private function __construct()
    {
    }

    public static function parseServerHandshake(string $payload): ServerHandshake
    {
        $length = strlen($payload);

        if ($length < 1) {
            throw new ProtocolException('Empty MySQL handshake packet');
        }

        $offset = 0;
        $protocolVersion = ord($payload[$offset]);
        $offset++;

        if ($protocolVersion !== 10) {
            throw new ProtocolException('Unsupported MySQL protocol version: ' . $protocolVersion);
        }

        $serverVersion = PacketCodec::readNulTerminatedString($payload, $offset);

        if ($offset + 4 > $length) {
            throw new ProtocolException('Truncated MySQL handshake packet');
        }

        $connectionId = PacketCodec::readUnsignedInt($payload, $offset);

        if ($offset + 8 + 1 + 2 > $length) {
            throw new ProtocolException('Truncated MySQL handshake packet');
        }

        $saltPartOne = substr($payload, $offset, 8);
        $offset += 8;
        $filler = ord($payload[$offset]);
        $offset++;

        if ($filler !== 0) {
            throw new ProtocolException('Invalid MySQL handshake filler byte');
        }

        $capabilitiesLow = PacketCodec::readUnsignedShort($payload, $offset);

        if ($offset >= $length) {
            return new ServerHandshake(
                $protocolVersion,
                $serverVersion,
                $connectionId,
                $saltPartOne,
                $capabilitiesLow,
                0,
                0,
                'mysql_native_password',
            );
        }

        if ($offset + 1 + 2 + 2 + 1 + 10 > $length) {
            throw new ProtocolException('Truncated MySQL handshake packet');
        }

        $charset = ord($payload[$offset]);
        $offset++;
        $statusFlags = PacketCodec::readUnsignedShort($payload, $offset);
        $capabilitiesHigh = PacketCodec::readUnsignedShort($payload, $offset);
        $capabilities = $capabilitiesLow | ($capabilitiesHigh << 16);
        $authPluginDataLength = ord($payload[$offset]);
        $offset++;
        $offset += 10;

        $saltPartTwo = '';

        if (($capabilities & Protocol::CLIENT_SECURE_CONNECTION) !== 0) {
            $partTwoLength = max(13, $authPluginDataLength - 8);

            if ($offset + $partTwoLength <= $length) {
                $saltPartTwo = substr($payload, $offset, $partTwoLength);
                $offset += $partTwoLength;
            }
        }

        $salt = $saltPartOne . $saltPartTwo;
        $salt = rtrim($salt, "\x00");

        if (strlen($salt) > 20) {
            $salt = substr($salt, 0, 20);
        }

        $authPluginName = 'mysql_native_password';

        if (($capabilities & Protocol::CLIENT_PLUGIN_AUTH) !== 0 && $offset < $length) {
            $end = strpos($payload, "\x00", $offset);

            if ($end === false) {
                $authPluginName = substr($payload, $offset);
            } else {
                $authPluginName = substr($payload, $offset, $end - $offset);
            }
        }

        return new ServerHandshake(
            $protocolVersion,
            $serverVersion,
            $connectionId,
            $salt,
            $capabilities,
            $charset,
            $statusFlags,
            $authPluginName,
        );
    }

    /**
     * @return array{payload: string, capabilities: int}
     */
    public static function buildSslRequest(
        ServerHandshake $handshake,
        string $database,
        int $charsetId = Protocol::CHARSET_UTF8MB4,
    ): array {
        $capabilities = self::negotiateCapabilities($handshake, $database, true);
        $payload = pack('V', $capabilities)
            . pack('V', 0x01000000)
            . chr($charsetId & 0xFF)
            . str_repeat("\x00", 23);

        return [
            'payload' => $payload,
            'capabilities' => $capabilities,
        ];
    }

    /**
     * @return array{payload: string, capabilities: int}
     */
    public static function buildHandshakeResponse(
        ServerHandshake $handshake,
        string $username,
        string $password,
        string $database,
        int $charsetId = Protocol::CHARSET_UTF8MB4,
        bool $useSsl = false,
    ): array {
        $capabilities = self::negotiateCapabilities($handshake, $database, $useSsl);
        $plugin = $handshake->authPluginName !== '' ? $handshake->authPluginName : 'mysql_native_password';
        $authResponse = Auth::scramble($plugin, $password, $handshake->authPluginData);

        $payload = pack('V', $capabilities)
            . pack('V', 0x01000000)
            . chr($charsetId & 0xFF)
            . str_repeat("\x00", 23)
            . $username . "\x00"
            . chr(strlen($authResponse) & 0xFF)
            . $authResponse;

        if (($capabilities & Protocol::CLIENT_CONNECT_WITH_DB) !== 0) {
            $payload .= $database . "\x00";
        }

        if (($capabilities & Protocol::CLIENT_PLUGIN_AUTH) !== 0) {
            $payload .= $plugin . "\x00";
        }

        return [
            'payload' => $payload,
            'capabilities' => $capabilities,
        ];
    }

    private static function negotiateCapabilities(
        ServerHandshake $handshake,
        string $database,
        bool $useSsl,
    ): int {
        $desired = Protocol::CLIENT_LONG_PASSWORD
            | Protocol::CLIENT_FOUND_ROWS
            | Protocol::CLIENT_LONG_FLAG
            | Protocol::CLIENT_PROTOCOL_41
            | Protocol::CLIENT_TRANSACTIONS
            | Protocol::CLIENT_SECURE_CONNECTION
            | Protocol::CLIENT_MULTI_RESULTS
            | Protocol::CLIENT_PLUGIN_AUTH;

        if ($database !== '') {
            $desired |= Protocol::CLIENT_CONNECT_WITH_DB;
        }

        if ($handshake->supports(Protocol::CLIENT_DEPRECATE_EOF)) {
            $desired |= Protocol::CLIENT_DEPRECATE_EOF;
        }

        if ($useSsl) {
            $desired |= Protocol::CLIENT_SSL;
        }

        $capabilities = $desired & $handshake->capabilities;

        if (($capabilities & Protocol::CLIENT_PROTOCOL_41) === 0) {
            throw new ProtocolException('MySQL server does not support protocol 4.1');
        }

        if (($capabilities & Protocol::CLIENT_SECURE_CONNECTION) === 0) {
            throw new ProtocolException('MySQL server does not support secure authentication');
        }

        if ($useSsl && ($capabilities & Protocol::CLIENT_SSL) === 0) {
            throw new ProtocolException('MySQL server does not support TLS');
        }

        return $capabilities;
    }

    /**
     * @return array{plugin: string, salt: string}
     */
    public static function parseAuthSwitchRequest(string $payload): array
    {
        if ($payload === '' || ord($payload[0]) !== Protocol::AUTH_SWITCH) {
            throw new ProtocolException('Invalid auth switch request');
        }

        $offset = 1;
        $plugin = PacketCodec::readNulTerminatedString($payload, $offset);
        $salt = rtrim(substr($payload, $offset), "\x00");

        if (strlen($salt) > 20) {
            $salt = substr($salt, 0, 20);
        }

        return [
            'plugin' => $plugin,
            'salt' => $salt,
        ];
    }

    /**
     * @return array{affectedRows: int, lastInsertId: int, statusFlags: int, warnings: int}
     */
    public static function parseOkPacket(string $payload): array
    {
        if ($payload === '') {
            throw new ProtocolException('Empty MySQL OK packet');
        }

        $header = ord($payload[0]);

        if ($header !== 0x00 && $header !== 0xFE) {
            throw new ProtocolException('Invalid MySQL OK packet header');
        }

        $offset = 1;
        $affectedRows = PacketCodec::readLenencInt($payload, $offset);
        $lastInsertId = PacketCodec::readLenencInt($payload, $offset);
        $statusFlags = 0;
        $warnings = 0;

        if ($offset + 4 <= strlen($payload)) {
            $statusFlags = PacketCodec::readUnsignedShort($payload, $offset);
            $warnings = PacketCodec::readUnsignedShort($payload, $offset);
        }

        return [
            'affectedRows' => $affectedRows,
            'lastInsertId' => $lastInsertId,
            'statusFlags' => $statusFlags,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array{code: int, sqlState: string, message: string}
     */
    public static function parseErrPacket(string $payload): array
    {
        if ($payload === '' || ord($payload[0]) !== Protocol::AUTH_ERR) {
            throw new ProtocolException('Invalid MySQL ERR packet');
        }

        if (strlen($payload) < 3) {
            throw new ProtocolException('Truncated MySQL ERR packet');
        }

        $offset = 1;
        $code = PacketCodec::readUnsignedShort($payload, $offset);
        $sqlState = '';

        if ($offset < strlen($payload) && $payload[$offset] === '#') {
            if ($offset + 6 <= strlen($payload)) {
                $sqlState = substr($payload, $offset + 1, 5);
                $offset += 6;
            }
        }

        return [
            'code' => $code,
            'sqlState' => $sqlState,
            'message' => substr($payload, $offset),
        ];
    }
}
