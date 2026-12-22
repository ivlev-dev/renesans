<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Postgres\Internal\Protocol;

final class ProtocolTest extends TestCase
{
    #[Test]
    public function buildsStartupMessageWithRequiredParameters(): void
    {
        $message = Protocol::startupMessage('alice', 'app', 'renesans');
        $unpacked = \unpack('Nlength', \substr($message, 0, 4));
        self::assertIsArray($unpacked);
        self::assertSame(\strlen($message), $unpacked['length']);
        $body = \substr($message, 4);
        $version = \unpack('Nvalue', \substr($body, 0, 4));
        self::assertIsArray($version);
        self::assertSame(Protocol::PROTOCOL_VERSION, $version['value']);
        $pairs = \substr($body, 4);
        self::assertStringContainsString("user\0alice\0", $pairs);
        self::assertStringContainsString("database\0app\0", $pairs);
        self::assertStringContainsString("client_encoding\0UTF8\0", $pairs);
        self::assertStringContainsString("application_name\0renesans\0", $pairs);
        self::assertStringEndsWith("\0", $pairs);
    }

    #[Test]
    public function buildsFrontendMessagesWithLengthPrefix(): void
    {
        self::assertSame('Q' . \pack('N', 13) . "SELECT 1\0", Protocol::query('SELECT 1'));
        self::assertSame('X' . \pack('N', 4), Protocol::terminate());
        self::assertSame('p' . \pack('N', 11) . "secret\0", Protocol::password('secret'));
        self::assertSame('S' . \pack('N', 4), Protocol::sync());
    }

    #[Test]
    public function buildsExtendedQueryMessages(): void
    {
        $parse = Protocol::parse('SELECT $1');
        self::assertSame('P', $parse[0]);
        $length = \unpack('Nvalue', \substr($parse, 1, 4));
        self::assertIsArray($length);
        self::assertSame(\strlen($parse) - 1, $length['value']);
        self::assertSame("\0SELECT \$1\0" . \pack('n', 0), \substr($parse, 5));

        $bind = Protocol::bind([null, 'abc', '']);
        $expectedPayload = "\0\0"
            . \pack('n', 0)
            . \pack('n', 3)
            . \pack('N', 0xFFFFFFFF)
            . \pack('N', 3) . 'abc'
            . \pack('N', 0)
            . \pack('n', 0);
        self::assertSame('B' . \pack('N', \strlen($expectedPayload) + 4) . $expectedPayload, $bind);

        self::assertSame('D' . \pack('N', 6) . "P\0", Protocol::describePortal());
        self::assertSame('E' . \pack('N', 9) . "\0" . \pack('N', 0), Protocol::execute());
    }

    #[Test]
    public function buildsSslRequestAndNamedStatementMessages(): void
    {
        self::assertSame(
            \pack('N', 8) . \pack('N', Protocol::SSL_REQUEST_CODE),
            Protocol::sslRequest(),
        );

        $parse = Protocol::parse('SELECT $1', 'stmt_1');
        self::assertSame('P', $parse[0]);
        self::assertSame("stmt_1\0SELECT \$1\0" . \pack('n', 0), \substr($parse, 5));

        $bind = Protocol::bind(['abc'], 'portal_1', 'stmt_1');
        $expectedPayload = "portal_1\0stmt_1\0"
            . \pack('n', 0)
            . \pack('n', 1)
            . \pack('N', 3) . 'abc'
            . \pack('n', 0);
        self::assertSame('B' . \pack('N', \strlen($expectedPayload) + 4) . $expectedPayload, $bind);

        $close = Protocol::closeStatement('stmt_1');
        self::assertSame('C' . \pack('N', 12) . "Sstmt_1\0", $close);
    }

    #[Test]
    public function rejectsEmptyCloseStatementName(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Protocol::closeStatement('');
    }

    #[Test]
    public function buildsSaslMessages(): void
    {
        $initial = Protocol::saslInitialResponse('SCRAM-SHA-256', 'n,,n=user');
        self::assertSame('p', $initial[0]);
        self::assertSame("SCRAM-SHA-256\0" . \pack('N', 9) . 'n,,n=user', \substr($initial, 5));
        $response = Protocol::saslResponse('client-final');
        self::assertSame('p', $response[0]);
        self::assertSame('client-final', \substr($response, 5));
    }

    #[Test]
    public function parsesHeaderAndRejectsInvalidLengths(): void
    {
        self::assertSame(['type' => 'Z', 'length' => 5], Protocol::parseHeader('Z' . \pack('N', 5)));

        $this->expectException(ConnectionException::class);
        Protocol::parseHeader('Z' . \pack('N', 3));
    }

    #[Test]
    public function parsesErrorResponseFields(): void
    {
        $payload = 'SERROR' . "\0" . 'C23505' . "\0" . 'Mduplicate key' . "\0" . 'Ddetail' . "\0" . "\0";
        self::assertSame(
            ['S' => 'ERROR', 'C' => '23505', 'M' => 'duplicate key', 'D' => 'detail'],
            Protocol::parseErrorResponse($payload),
        );
    }

    #[Test]
    public function parsesRowDescriptionAndDataRow(): void
    {
        $rowDescription = \pack('n', 2)
            . "id\0" . \pack('N', 0) . \pack('n', 1) . \pack('N', 23) . \pack('n', 4) . \pack('N', 0xFFFFFFFF) . \pack('n', 0)
            . "name\0" . \pack('N', 0) . \pack('n', 2) . \pack('N', 25) . \pack('n', 0xFFFF) . \pack('N', 0xFFFFFFFF) . \pack('n', 0);
        self::assertSame(
            [
                ['name' => 'id', 'typeOid' => 23, 'format' => 0],
                ['name' => 'name', 'typeOid' => 25, 'format' => 0],
            ],
            Protocol::parseRowDescription($rowDescription),
        );

        $dataRow = \pack('n', 3)
            . \pack('N', 0xFFFFFFFF)
            . \pack('N', 1) . 't'
            . \pack('N', 5) . 'hello';
        self::assertSame([null, 't', 'hello'], Protocol::parseDataRow($dataRow));
    }

    #[Test]
    public function rejectsMalformedDataRow(): void
    {
        $this->expectException(ConnectionException::class);
        Protocol::parseDataRow(\pack('n', 1) . \pack('N', 10) . 'abc');
    }

    #[Test]
    public function parsesCommandCompleteReadyParameterStatusAndAuthentication(): void
    {
        self::assertSame('INSERT 0 3', Protocol::parseCommandComplete("INSERT 0 3\0"));
        self::assertSame('T', Protocol::parseReadyForQuery('T'));
        self::assertSame(['client_encoding', 'UTF8'], Protocol::parseParameterStatus("client_encoding\0UTF8\0"));
        self::assertSame(['pid' => 123, 'secret' => 456], Protocol::parseBackendKeyData(\pack('N', 123) . \pack('N', 456)));
        self::assertSame(['code' => 5, 'data' => 'abcd'], Protocol::parseAuthentication(\pack('N', 5) . 'abcd'));
    }
}
