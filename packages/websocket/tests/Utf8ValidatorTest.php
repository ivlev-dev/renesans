<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebSocket\Exception\ProtocolException;
use Renesans\WebSocket\Internal\FrameCodec;
use Renesans\WebSocket\Internal\Utf8Validator;
use Renesans\WebSocket\Opcode;
use Renesans\WebSocket\Tests\Support\ScriptedTransport;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketOptions;

require_once __DIR__ . '/Support/ScriptedTransport.php';

final class Utf8ValidatorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function validAndInvalidProvider(): iterable
    {
        yield 'empty' => ['', true];
        yield 'ascii' => ['hello world', true];
        yield 'cyrillic' => ['привет мир', true];
        yield 'emoji' => ["\xF0\x9F\x98\x80", true];
        yield 'max code point' => ["\xF4\x8F\xBF\xBF", true];
        yield 'lone continuation' => ["\x80", false];
        yield 'overlong 2 byte' => ["\xC0\xAF", false];
        yield 'overlong 3 byte' => ["\xE0\x80\xAF", false];
        yield 'overlong 4 byte' => ["\xF0\x80\x80\xAF", false];
        yield 'surrogate' => ["\xED\xA0\x80", false];
        yield 'above max' => ["\xF4\x90\x80\x80", false];
        yield 'truncated sequence' => ["\xD0", false];
        yield 'bad continuation' => ["\xD0\x20", false];
        yield 'invalid lead' => ["\xF5\x80\x80\x80", false];
    }

    #[Test]
    #[DataProvider('validAndInvalidProvider')]
    public function validatesCompleteString(string $value, bool $expected): void
    {
        self::assertSame($expected, Utf8Validator::isValid($value));
    }

    #[Test]
    public function validatesIncrementallyAcrossBoundaries(): void
    {
        $validator = new Utf8Validator();
        self::assertTrue($validator->feed('hello ', false));
        self::assertTrue($validator->feed("\xD0", false));
        self::assertTrue($validator->feed("\xBF", false));
        self::assertTrue($validator->feed('мир', true));

        $incomplete = new Utf8Validator();
        self::assertTrue($incomplete->feed("\xF0\x9F", false));
        self::assertFalse($incomplete->feed('', true));

        $broken = new Utf8Validator();
        self::assertTrue($broken->feed("\xD0", false));
        self::assertFalse($broken->feed('x', false));
    }

    #[Test]
    public function fragmentedTextFramesCanSplitMultiByteCharactersAndInvalidFails1007(): void
    {
        $initial = FrameCodec::encode(Opcode::Text, "\xD0", false)
            . FrameCodec::encode(Opcode::Continuation, "\xBF", false)
            . FrameCodec::encode(Opcode::Continuation, "\xD0\xB8", true);
        $transport = new ScriptedTransport([$initial]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        $message = $connection->receive(0.5);
        self::assertNotNull($message);
        self::assertSame('пи', $message->payload);

        $invalid = FrameCodec::encode(Opcode::Text, "\xD0", false)
            . FrameCodec::encode(Opcode::Continuation, "\x20", true);
        $transport = new ScriptedTransport([$invalid]);
        $connection = new WebSocketConnection($transport, true, new WebSocketOptions());

        try {
            $connection->receive(0.5);
            self::fail('Expected ProtocolException');
        } catch (ProtocolException $error) {
            self::assertSame(1007, $error->getCloseCode());
        }
    }

    #[Test]
    public function optionsValidateOriginAllowlistAndTlsSettings(): void
    {
        $options = new WebSocketOptions(
            allowedOrigins: ['HTTPS://App.Example.com:443', 'https://app.example.com', 'http://localhost:3000'],
        );
        self::assertSame(
            ['https://app.example.com', 'http://localhost:3000'],
            $options->allowedOrigins,
        );
        self::assertTrue($options->tlsVerifyPeer);
        self::assertTrue($options->tlsVerifyPeerName);
        self::assertFalse($options->tlsAllowSelfSigned);

        foreach (['', 'null', 'not-an-origin', 'https://app.example.com/path', 'ftp://app.example.com'] as $invalid) {
            try {
                new WebSocketOptions(allowedOrigins: [$invalid]);
                self::fail('Expected invalid allowed origin: ' . $invalid);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
