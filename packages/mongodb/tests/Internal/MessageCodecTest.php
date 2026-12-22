<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests\Internal;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\MongoDb\Bson\Decoder;
use Renesans\MongoDb\Bson\Encoder;
use Renesans\MongoDb\Exception\MongoException;
use Renesans\MongoDb\Internal\MessageCodec;

final class MessageCodecTest extends TestCase
{
    #[Test]
    public function encodesOpMsgRequest(): void
    {
        $codec = new MessageCodec();
        $message = $codec->encodeRequest(7, ['ping' => 1, '$db' => 'admin']);
        $header = \unpack('Vlength/VrequestId/VresponseTo/VopCode', \substr($message, 0, 16));

        $this->assertIsArray($header);
        $this->assertSame(\strlen($message), $header['length']);
        $this->assertSame(7, $header['requestId']);
        $this->assertSame(0, $header['responseTo']);
        $this->assertSame(2013, $header['opCode']);
        $flags = \unpack('Vvalue', \substr($message, 16, 4));
        $this->assertIsArray($flags);
        $this->assertSame(0, $flags['value']);
        $this->assertSame(0, \ord($message[20]));
        $this->assertSame(
            ['ping' => 1, '$db' => 'admin'],
            Decoder::decodeDocument(\substr($message, 21)),
        );
    }

    #[Test]
    public function decodesOpMsgResponse(): void
    {
        $codec = new MessageCodec();
        $bytes = $this->buildResponse(11, 5, ['ok' => 1.0, 'cursor' => ['id' => 0, 'firstBatch' => []]]);

        $decoded = $codec->decodeResponse($bytes, 5);

        $this->assertSame(1.0, $decoded['ok']);
        $this->assertSame([], $decoded['cursor']['firstBatch']);
    }

    #[Test]
    public function rejectsWrongResponseTo(): void
    {
        $codec = new MessageCodec();
        $bytes = $this->buildResponse(11, 5, ['ok' => 1.0]);

        $this->expectException(MongoException::class);

        $codec->decodeResponse($bytes, 6);
    }

    #[Test]
    public function rejectsWrongOpCode(): void
    {
        $codec = new MessageCodec();
        $bytes = $this->buildResponse(11, 5, ['ok' => 1.0], opCode: 2010);

        $this->expectException(MongoException::class);

        $codec->decodeResponse($bytes, 5);
    }

    #[Test]
    public function rejectsCompressedResponses(): void
    {
        $codec = new MessageCodec();
        $bytes = $this->buildResponse(11, 5, ['ok' => 1.0], opCode: 2012);

        $this->expectException(MongoException::class);

        $codec->decodeResponse($bytes, 5);
    }

    #[Test]
    public function rejectsMoreToComeFlag(): void
    {
        $codec = new MessageCodec();
        $bytes = $this->buildResponse(11, 5, ['ok' => 1.0], flags: 2);

        $this->expectException(MongoException::class);

        $codec->decodeResponse($bytes, 5);
    }

    #[Test]
    public function rejectsChecksumFlag(): void
    {
        $codec = new MessageCodec();
        $bytes = $this->buildResponse(11, 5, ['ok' => 1.0], flags: 1);

        $this->expectException(MongoException::class);

        $codec->decodeResponse($bytes, 5);
    }

    #[Test]
    public function rejectsSectionKindOne(): void
    {
        $codec = new MessageCodec();
        $bytes = $this->buildResponse(11, 5, ['ok' => 1.0], sectionKind: 1);

        $this->expectException(MongoException::class);

        $codec->decodeResponse($bytes, 5);
    }

    #[Test]
    public function rejectsUnknownSectionKind(): void
    {
        $codec = new MessageCodec();
        $bytes = $this->buildResponse(11, 5, ['ok' => 1.0], sectionKind: 9);

        $this->expectException(MongoException::class);

        $codec->decodeResponse($bytes, 5);
    }

    #[Test]
    public function decodesResponseFromHeaderAndRestParts(): void
    {
        $codec = new MessageCodec();
        $bytes = $this->buildResponse(11, 5, ['ok' => 1.0, 'value' => 'part']);

        $decoded = $codec->decodeResponseParts(\substr($bytes, 0, 16), \substr($bytes, 16), 5);

        $this->assertSame(1.0, $decoded['ok']);
        $this->assertSame('part', $decoded['value']);
    }

    #[Test]
    public function rejectsLengthMismatchAndTruncatedMessages(): void
    {
        $codec = new MessageCodec();
        $valid = $this->buildResponse(11, 5, ['ok' => 1.0]);

        foreach (['', \substr($valid, 0, 10), $valid . "\0", \substr($valid, 0, -1)] as $invalid) {
            try {
                $codec->decodeResponse($invalid, 5);
                $this->fail('Expected MongoException');
            } catch (MongoException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param int<0, 255> $sectionKind
     */
    private function buildResponse(
        int $requestId,
        int $responseTo,
        array $document,
        int $opCode = 2013,
        int $flags = 0,
        int $sectionKind = 0,
    ): string {
        $bson = Encoder::encodeDocument($document);
        $body = \pack('V', $flags) . \chr($sectionKind) . $bson;
        $length = 16 + \strlen($body);

        return \pack('VVVV', $length, $requestId, $responseTo, $opCode) . $body;
    }
}
