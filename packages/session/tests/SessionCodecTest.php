<?php

declare(strict_types=1);

namespace Renesans\Session\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Session\SessionCodec;

final class SessionCodecTest extends TestCase
{
    #[Test]
    public function itRoundTripsSupportedTypes(): void
    {
        $data = [
            'null' => null,
            'bool' => false,
            'int' => PHP_INT_MAX,
            'float' => 1.25,
            'string' => 'текст',
            'binary' => "\x00\xFF\xFE",
            'list' => [1, 'two', 3.0, null],
            'map' => [
                'nested' => ['key' => true],
                0 => 'list-like-string-key',
            ],
        ];

        $encoded = SessionCodec::encode($data);
        self::assertSame($data, SessionCodec::decode($encoded));
    }

    #[Test]
    public function itRoundTripsEnvelope(): void
    {
        $payload = ['user' => 42, 'roles' => ['admin', 'user'], 'score' => 1.5];
        $encoded = SessionCodec::encodeEnvelope($payload, 1700000000);

        self::assertSame([
            'expiresAt' => 1700000000,
            'data' => $payload,
        ], SessionCodec::decodeEnvelope($encoded));
    }

    #[Test]
    public function itUpdatesEnvelopeMetadataWithoutReencodingPayload(): void
    {
        $payload = ['user' => 42, 'lastActivityAt' => 1000];
        $encoded = SessionCodec::encodeEnvelope($payload, 2000);
        $header = substr($encoded, 0, SessionCodec::ENVELOPE_HEADER_LENGTH);
        $body = substr($encoded, SessionCodec::ENVELOPE_HEADER_LENGTH);
        $updatedHeader = SessionCodec::updateEnvelopeHeader($header, 2100, 1100);
        self::assertNotNull($updatedHeader);
        self::assertSame(SessionCodec::ENVELOPE_HEADER_LENGTH, strlen($updatedHeader));
        $updated = $updatedHeader . $body;

        self::assertSame([
            'expiresAt' => 2100,
            'data' => ['user' => 42, 'lastActivityAt' => 1100],
        ], SessionCodec::decodeEnvelope($updated));

        self::assertNull(SessionCodec::parseEnvelopeHeader('not-a-header'));
        self::assertNull(SessionCodec::updateEnvelopeHeader('not-a-header', 2100, 1100));
    }

    #[Test]
    public function itReturnsNullForInvalidPayloads(): void
    {
        self::assertNull(SessionCodec::decode(''));
        self::assertNull(SessionCodec::decode('not-base64!'));
        self::assertNull(SessionCodec::decode(base64_encode('')));
        self::assertNull(SessionCodec::decode(base64_encode('not-json')));
        self::assertNull(SessionCodec::decode(base64_encode('"string"')));
        self::assertNull(SessionCodec::decodeEnvelope(''));
        self::assertNull(SessionCodec::decodeEnvelope(base64_encode('{"t":"a","v":[]}')));
    }

    #[Test]
    public function itRejectsNonStringTopLevelKeysOnDecode(): void
    {
        $encoded = (new \ReflectionMethod(SessionCodec::class, 'encode'))->invoke(null, [0 => 'value']);
        self::assertIsString($encoded);

        self::assertNull(SessionCodec::decode($encoded));
    }

    #[Test]
    public function itRejectsUnsupportedAndDeepValues(): void
    {
        try {
            SessionCodec::encode(['object' => new \stdClass()]);
            self::fail('Expected unsupported value exception');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            SessionCodec::encode(['float' => INF]);
            self::fail('Expected non-finite float exception');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $deep = [];

        for ($i = 0; $i < SessionCodecDepthHelper::MAX_DEPTH + 1; $i++) {
            $deep = ['level' => $deep];
        }

        try {
            SessionCodec::encode(['root' => $deep]);
            self::fail('Expected depth exception');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function assertSerializableAcceptsScalarsAndArrays(): void
    {
        SessionCodec::assertSerializable(null);
        SessionCodec::assertSerializable(true);
        SessionCodec::assertSerializable(1);
        SessionCodec::assertSerializable(1.5);
        SessionCodec::assertSerializable('value');
        SessionCodec::assertSerializable(['nested' => [1, 2.0, false, null]]);

        $this->expectException(InvalidArgumentException::class);
        SessionCodec::assertSerializable(['bad' => new \stdClass()]);
    }
}

final class SessionCodecDepthHelper
{
    public const int MAX_DEPTH = 64;
}
