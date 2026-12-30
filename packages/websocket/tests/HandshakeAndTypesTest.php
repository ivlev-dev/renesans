<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebSocket\CloseCode;
use Renesans\WebSocket\Exception\MessageTooBigException;
use Renesans\WebSocket\Exception\ProtocolException;
use Renesans\WebSocket\Internal\Handshake;
use Renesans\WebSocket\Message;
use Renesans\WebSocket\Opcode;
use Renesans\WebSocket\WebSocketOptions;

final class HandshakeAndTypesTest extends TestCase
{
    #[Test]
    public function acceptKeyMatchesRfcExample(): void
    {
        $this->assertSame(
            's3pPLMBiTxaQ9kYGzzhZRbK+xOo=',
            Handshake::acceptKey('dGhlIHNhbXBsZSBub25jZQ=='),
        );
    }

    #[Test]
    public function validatesSecWebSocketKey(): void
    {
        $this->assertTrue(Handshake::isValidKey('dGhlIHNhbXBsZSBub25jZQ=='));
        $this->assertTrue(Handshake::isValidKey(\base64_encode(\random_bytes(16))));
        $this->assertTrue(Handshake::isValidKey(' ' . \base64_encode(\random_bytes(16)) . ' '));

        $this->assertFalse(Handshake::isValidKey(''));
        $this->assertFalse(Handshake::isValidKey('abc'));
        $this->assertFalse(Handshake::isValidKey(\base64_encode('short')));
        $this->assertFalse(Handshake::isValidKey('!!!!'));
        $this->assertFalse(Handshake::isValidKey(\base64_encode(\random_bytes(15))));
        $this->assertFalse(Handshake::isValidKey(\base64_encode(\random_bytes(17))));
    }

    #[Test]
    public function parsesHeaderTokensAndProtocols(): void
    {
        $this->assertSame(
            ['upgrade', 'websocket', 'keep-alive'],
            Handshake::tokens(['Upgrade, websocket', 'keep-alive', 'upgrade']),
        );
        $this->assertTrue(Handshake::hasToken(['Keep-Alive, Upgrade'], 'upgrade'));
        $this->assertTrue(Handshake::hasToken(['keep-alive', 'UPGRADE'], 'upgrade'));
        $this->assertFalse(Handshake::hasToken(['Upgrade'], 'websocket'));
        $this->assertFalse(Handshake::hasToken(['Upgrades'], 'upgrade'));

        $this->assertThrows(
            \InvalidArgumentException::class,
            static fn () => Handshake::hasToken(['upgrade', 123], 'upgrade'),
        );
        $this->assertSame(
            ['Chat', 'v2', 'chat', 'superchat'],
            Handshake::protocols(['Chat, v2', 'chat, superchat, v2']),
        );
    }

    #[Test]
    public function selectsFirstOfferedSupportedProtocol(): void
    {
        $this->assertSame('v2', Handshake::selectProtocol(['unknown', 'v2', 'chat'], ['chat', 'v2']));
        $this->assertSame('chat', Handshake::selectProtocol(['chat'], ['chat', 'v2']));
        $this->assertNull(Handshake::selectProtocol(['unknown'], ['chat', 'v2']));
        $this->assertNull(Handshake::selectProtocol([], ['chat', 'v2']));
        $this->assertNull(Handshake::selectProtocol(['chat'], []));
    }

    #[Test]
    public function validatesOptions(): void
    {
        $options = new WebSocketOptions();
        $this->assertSame(1_048_576, $options->maxFrameBytes);
        $this->assertSame(16_777_216, $options->maxMessageBytes);
        $this->assertSame([], $options->subprotocols);
        $this->assertTrue($options->autoPong);

        $custom = new WebSocketOptions(1024, 4096, ['chat', 'v2'], false);
        $this->assertSame(['chat', 'v2'], $custom->subprotocols);
        $this->assertFalse($custom->autoPong);

        $this->assertThrows(\InvalidArgumentException::class, static fn () => new WebSocketOptions(0));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => new WebSocketOptions(10, 0));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => new WebSocketOptions(10, 10, ['']));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => new WebSocketOptions(10, 10, ['bad protocol']));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => new WebSocketOptions(10, 10, ['chat', 'chat']));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => self::createOptions([1_048_576, 16_777_216, [123]]));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => self::createOptions([1_048_576, 16_777_216, [], true, [123]]));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => new WebSocketOptions(tlsPeerName: "bad\0name"));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => new WebSocketOptions(writeTimeout: -1.0));
        $this->assertThrows(\InvalidArgumentException::class, static fn () => new WebSocketOptions(writeTimeout: \INF));
        $this->assertSame(1.0, $options->writeTimeout);
        $this->assertNull((new WebSocketOptions(writeTimeout: null))->writeTimeout);
    }

    #[Test]
    public function originNormalizationAndMatchingEnforceScheme(): void
    {
        $this->assertSame('https://example.com', Handshake::normalizeOrigin('HTTPS://Example.com:443'));
        $this->assertNull(Handshake::normalizeOrigin('ws://example.com'));
        $this->assertNull(Handshake::normalizeOrigin('wss://example.com'));
        $this->assertTrue(Handshake::originMatchesHost('http://example.com', 'example.com:80', 'http'));
        $this->assertTrue(Handshake::originMatchesHost('https://example.com', 'example.com:443', 'https'));
        $this->assertFalse(Handshake::originMatchesHost('https://example.com', 'example.com', 'http'));
        $this->assertFalse(Handshake::originMatchesHost('http://example.com', 'example.com', 'https'));
        $this->assertFalse(Handshake::originMatchesHost('http://example.com:8080', 'example.com', 'http'));
    }

    #[Test]
    public function validatesCloseCodes(): void
    {
        foreach ([1000, 1001, 1002, 1003, 1007, 1008, 1009, 1010, 1011, 1012, 1013, 1014, 3000, 3999, 4999] as $code) {
            $this->assertTrue(CloseCode::isValid($code), 'Code should be valid: ' . $code);
            CloseCode::assertValid($code);
        }

        foreach ([0, 999, 1004, 1005, 1006, 1015, 1016, 2000, 2999, 5000, 65535] as $code) {
            $this->assertFalse(CloseCode::isValid($code), 'Code should be invalid: ' . $code);
            $this->assertThrows(\InvalidArgumentException::class, static fn () => CloseCode::assertValid($code));
        }

        $this->assertSame(1000, CloseCode::Normal->value);
        $this->assertSame(1009, CloseCode::MessageTooBig->value);
        $this->assertSame(1015, CloseCode::TlsHandshake->value);
        $this->assertSame(1002, (new ProtocolException('x'))->getCloseCode());
        $this->assertSame(1009, (new MessageTooBigException())->getCloseCode());
    }

    #[Test]
    public function messageFactoryAndAccessors(): void
    {
        $text = Message::text('привет');
        $this->assertSame(Opcode::Text, $text->opcode);
        $this->assertSame('привет', $text->payload);
        $this->assertTrue($text->isText());
        $this->assertFalse($text->isBinary());

        $binary = Message::binary("\x00\xFF");
        $this->assertSame(Opcode::Binary, $binary->opcode);
        $this->assertSame("\x00\xFF", $binary->payload);
        $this->assertTrue($binary->isBinary());
        $this->assertFalse($binary->isText());

        $this->assertThrows(\InvalidArgumentException::class, static fn () => new Message(Opcode::Ping, 'x'));
    }

    /**
     * @param list<mixed> $arguments
     */
    private static function createOptions(array $arguments): WebSocketOptions
    {
        $options = (new \ReflectionClass(WebSocketOptions::class))->newInstanceArgs($arguments);

        return $options;
    }

    /**
     * @param class-string<\Throwable> $exceptionClass
     */
    private function assertThrows(string $exceptionClass, callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exceptionClass, $error);

            return;
        }

        $this->fail('Expected ' . $exceptionClass);
    }
}
