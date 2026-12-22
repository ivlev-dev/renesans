<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Mysql\Internal\Auth;
use Renesans\Database\Mysql\Internal\Handshake;
use Renesans\Database\Mysql\Internal\PacketCodec;
use Renesans\Database\Mysql\Internal\Protocol;
use Renesans\Database\Mysql\Internal\ProtocolException;

final class HandshakeTest extends TestCase
{
    private function buildHandshakePayload(int $capabilities, string $plugin = 'caching_sha2_password'): string
    {
        $salt = '12345678abcdefghijkl';
        $low = $capabilities & 0xFFFF;
        $high = ($capabilities >> 16) & 0xFFFF;

        return "\x0A"
            . "8.0.36-renesans\x00"
            . pack('V', 4242)
            . substr($salt, 0, 8)
            . "\x00"
            . pack('v', $low)
            . chr(Protocol::CHARSET_UTF8MB4)
            . pack('v', 0x0002)
            . pack('v', $high)
            . chr(21)
            . str_repeat("\x00", 10)
            . substr($salt, 8) . "\x00"
            . $plugin . "\x00";
    }

    #[Test]
    public function parsesHandshakeV10WithCachingSha2Plugin(): void
    {
        $capabilities = Protocol::CLIENT_LONG_PASSWORD
            | Protocol::CLIENT_PROTOCOL_41
            | Protocol::CLIENT_SECURE_CONNECTION
            | Protocol::CLIENT_PLUGIN_AUTH
            | Protocol::CLIENT_DEPRECATE_EOF;
        $payload = $this->buildHandshakePayload($capabilities);
        $handshake = Handshake::parseServerHandshake($payload);

        self::assertSame(10, $handshake->protocolVersion);
        self::assertSame('8.0.36-renesans', $handshake->serverVersion);
        self::assertSame(4242, $handshake->connectionId);
        self::assertSame('12345678abcdefghijkl', $handshake->authPluginData);
        self::assertSame(20, strlen($handshake->authPluginData));
        self::assertSame($capabilities, $handshake->capabilities);
        self::assertSame(45, $handshake->charset);
        self::assertSame(2, $handshake->statusFlags);
        self::assertSame('caching_sha2_password', $handshake->authPluginName);
        self::assertTrue($handshake->supports(Protocol::CLIENT_DEPRECATE_EOF));
        self::assertFalse($handshake->supports(Protocol::CLIENT_CONNECT_WITH_DB));
    }

    #[Test]
    public function buildsHandshakeResponse41WithDatabaseAndPlugin(): void
    {
        $capabilities = Protocol::CLIENT_LONG_PASSWORD
            | Protocol::CLIENT_PROTOCOL_41
            | Protocol::CLIENT_SECURE_CONNECTION
            | Protocol::CLIENT_PLUGIN_AUTH
            | Protocol::CLIENT_CONNECT_WITH_DB
            | Protocol::CLIENT_TRANSACTIONS
            | Protocol::CLIENT_DEPRECATE_EOF;
        $handshake = Handshake::parseServerHandshake($this->buildHandshakePayload($capabilities));
        $response = Handshake::buildHandshakeResponse($handshake, 'app', 'secret', 'renesans');
        $payload = $response['payload'];

        self::assertSame(
            Protocol::CLIENT_DEPRECATE_EOF,
            $response['capabilities'] & Protocol::CLIENT_DEPRECATE_EOF,
        );
        self::assertSame(
            Protocol::CLIENT_CONNECT_WITH_DB,
            $response['capabilities'] & Protocol::CLIENT_CONNECT_WITH_DB,
        );

        $capabilitiesValue = unpack('Vvalue', substr($payload, 0, 4));
        self::assertIsArray($capabilitiesValue);
        self::assertSame($response['capabilities'], $capabilitiesValue['value']);
        $flags = unpack('Vvalue', substr($payload, 4, 4));
        self::assertIsArray($flags);
        self::assertSame(0x01000000, $flags['value']);
        self::assertSame(Protocol::CHARSET_UTF8MB4, ord($payload[8]));
        self::assertSame(str_repeat("\x00", 23), substr($payload, 9, 23));

        $offset = 32;
        $username = PacketCodec::readNulTerminatedString($payload, $offset);
        self::assertSame('app', $username);

        $authLength = ord($payload[$offset]);
        $offset++;
        $authResponse = substr($payload, $offset, $authLength);
        $offset += $authLength;
        self::assertSame(Auth::cachingSha2Password('secret', $handshake->authPluginData), $authResponse);

        $database = PacketCodec::readNulTerminatedString($payload, $offset);
        self::assertSame('renesans', $database);

        $plugin = PacketCodec::readNulTerminatedString($payload, $offset);
        self::assertSame('caching_sha2_password', $plugin);
        self::assertSame(strlen($payload), $offset);
    }

    #[Test]
    public function buildsSslRequestAndNegotiatesTlsCapability(): void
    {
        $capabilities = Protocol::CLIENT_LONG_PASSWORD
            | Protocol::CLIENT_PROTOCOL_41
            | Protocol::CLIENT_SECURE_CONNECTION
            | Protocol::CLIENT_PLUGIN_AUTH
            | Protocol::CLIENT_SSL
            | Protocol::CLIENT_CONNECT_WITH_DB;
        $handshake = Handshake::parseServerHandshake($this->buildHandshakePayload($capabilities));

        $sslRequest = Handshake::buildSslRequest($handshake, 'renesans', 45);
        $payload = $sslRequest['payload'];

        self::assertSame(32, \strlen($payload));
        $capabilitiesValue = \unpack('Vvalue', \substr($payload, 0, 4));
        self::assertIsArray($capabilitiesValue);
        self::assertSame($sslRequest['capabilities'], $capabilitiesValue['value']);
        self::assertNotSame(0, $sslRequest['capabilities'] & Protocol::CLIENT_SSL);
        $flags = \unpack('Vvalue', \substr($payload, 4, 4));
        self::assertIsArray($flags);
        self::assertSame(0x01000000, $flags['value']);
        self::assertSame(45, \ord($payload[8]));
        self::assertSame(\str_repeat("\x00", 23), \substr($payload, 9, 23));

        $response = Handshake::buildHandshakeResponse(
            $handshake,
            'app',
            'secret',
            'renesans',
            45,
            true,
        );
        self::assertSame($sslRequest['capabilities'], $response['capabilities']);
        self::assertNotSame(0, $response['capabilities'] & Protocol::CLIENT_SSL);
    }

    #[Test]
    public function rejectsSslRequestWhenServerDoesNotAdvertiseTls(): void
    {
        $capabilities = Protocol::CLIENT_LONG_PASSWORD
            | Protocol::CLIENT_PROTOCOL_41
            | Protocol::CLIENT_SECURE_CONNECTION
            | Protocol::CLIENT_PLUGIN_AUTH;
        $handshake = Handshake::parseServerHandshake($this->buildHandshakePayload($capabilities));

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('does not support TLS');

        Handshake::buildSslRequest($handshake, 'renesans');
    }

    #[Test]
    public function omitsDatabaseWhenNotRequested(): void
    {
        $capabilities = Protocol::CLIENT_PROTOCOL_41
            | Protocol::CLIENT_SECURE_CONNECTION
            | Protocol::CLIENT_PLUGIN_AUTH
            | Protocol::CLIENT_CONNECT_WITH_DB;
        $handshake = Handshake::parseServerHandshake(
            $this->buildHandshakePayload($capabilities, 'mysql_native_password'),
        );
        $response = Handshake::buildHandshakeResponse($handshake, 'root', '', '');
        $payload = $response['payload'];

        self::assertSame(0, $response['capabilities'] & Protocol::CLIENT_CONNECT_WITH_DB);

        $offset = 32;
        PacketCodec::readNulTerminatedString($payload, $offset);
        self::assertSame(0, ord($payload[$offset]));
        $offset++;
        $plugin = PacketCodec::readNulTerminatedString($payload, $offset);

        self::assertSame('mysql_native_password', $plugin);
        self::assertSame(strlen($payload), $offset);
    }

    #[Test]
    public function parsesAuthSwitchRequest(): void
    {
        $salt = 'abcdefghij0123456789';
        $switch = Handshake::parseAuthSwitchRequest(
            "\xFE" . "mysql_native_password\x00" . $salt . "\x00",
        );

        self::assertSame('mysql_native_password', $switch['plugin']);
        self::assertSame($salt, $switch['salt']);
    }

    #[Test]
    public function parsesOkPacketFields(): void
    {
        $payload = "\x00"
            . PacketCodec::encodeLenencInt(3)
            . PacketCodec::encodeLenencInt(77)
            . pack('v', 2)
            . pack('v', 1);

        $ok = Handshake::parseOkPacket($payload);

        self::assertSame(3, $ok['affectedRows']);
        self::assertSame(77, $ok['lastInsertId']);
        self::assertSame(2, $ok['statusFlags']);
        self::assertSame(1, $ok['warnings']);
    }

    #[Test]
    public function parsesErrPacketFields(): void
    {
        $payload = "\xFF" . pack('v', 1062) . '#23000' . 'Duplicate entry';
        $error = Handshake::parseErrPacket($payload);

        self::assertSame(1062, $error['code']);
        self::assertSame('23000', $error['sqlState']);
        self::assertSame('Duplicate entry', $error['message']);
    }

    #[Test]
    public function rejectsUnsupportedProtocolVersion(): void
    {
        $this->expectException(ProtocolException::class);
        Handshake::parseServerHandshake("\x09" . "5.7.0\x00");
    }

    #[Test]
    public function authHelpersProduceExpectedScrambles(): void
    {
        $salt = '12345678901234567890';

        self::assertSame(
            '0f8b9033e0897c0a8338ebe3dea9010dda47ab56',
            bin2hex(Auth::mysqlNativePassword('secret', $salt)),
        );
        self::assertSame(
            '51ecd6dedbd34d5445c0a190d4f51acf0d23b94db66c91f3f789faa9193751cd',
            bin2hex(Auth::cachingSha2Password('secret', $salt)),
        );
        self::assertSame('', Auth::mysqlNativePassword('', $salt));
        self::assertSame('', Auth::cachingSha2Password('', $salt));
        self::assertSame('', Auth::scramble('mysql_native_password', '', $salt));
    }

    #[Test]
    public function xorsPasswordWithSaltRepeatedly(): void
    {
        self::assertSame("\x01\x00\x01\x00", Auth::xorWithSalt("\x00\x00\x00\x00", "\x01\x00"));
        self::assertSame("\x00\x03\x02", Auth::xorWithSalt('abc', 'a'));
    }
}
