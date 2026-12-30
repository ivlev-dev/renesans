<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Internal;

use Renesans\MongoDb\Bson\Decoder;
use Renesans\MongoDb\Bson\Encoder;
use Renesans\MongoDb\Exception\MongoException;

/**
 * @internal
 */
final class MessageCodec
{
    public const OP_MSG = 2013;

    public const OP_COMPRESSED = 2012;

    public const HEADER_SIZE = 16;

    public const MAX_MESSAGE_SIZE = 48_000_000;

    private const FLAG_CHECKSUM_PRESENT = 1;

    private const FLAG_MORE_TO_COME = 2;

    private const SECTION_KIND_BODY = 0;

    private const SECTION_KIND_DOCUMENT_SEQUENCE = 1;

    /**
     * @param array<string, mixed> $document
     */
    public function encodeRequest(int $requestId, array $document, int $responseTo = 0, int $flags = 0): string
    {
        $bson = Encoder::encodeDocument($document);
        $body = \pack('V', $flags) . "\x00" . $bson;
        $length = self::HEADER_SIZE + \strlen($body);

        if ($length > self::MAX_MESSAGE_SIZE) {
            throw new MongoException('MongoDB message exceeds maximum allowed size');
        }

        return \pack('VVVV', $length, $requestId, $responseTo, self::OP_MSG) . $body;
    }

    /**
     * @return array<string, mixed>
     */
    public function decodeResponse(string $bytes, ?int $expectedResponseTo = null): array
    {
        $total = \strlen($bytes);

        if ($total < self::HEADER_SIZE) {
            throw new MongoException('MongoDB message is shorter than its header');
        }

        $header = \substr($bytes, 0, self::HEADER_SIZE);
        $rest = \substr($bytes, self::HEADER_SIZE);

        return $this->decodeResponseParts($header, $rest, $expectedResponseTo);
    }

    /**
     * @return array<string, mixed>
     */
    public function decodeResponseParts(string $header, string $rest, ?int $expectedResponseTo = null): array
    {
        $restLength = \strlen($rest);
        $total = self::HEADER_SIZE + $restLength;
        $parts = \unpack('Vlength/VrequestId/VresponseTo/VopCode', $header);

        if (!\is_array($parts)) {
            throw new MongoException('Failed to decode MongoDB message header');
        }

        $length = (int) ($parts['length'] ?? 0);
        $responseTo = (int) ($parts['responseTo'] ?? 0);
        $opCode = (int) ($parts['opCode'] ?? 0);

        if ($length !== $total) {
            throw new MongoException(
                \sprintf('MongoDB message length mismatch: declared %d, actual %d', $length, $total),
            );
        }

        if ($opCode === self::OP_COMPRESSED) {
            throw new MongoException('Compressed MongoDB messages are not supported');
        }

        if ($opCode !== self::OP_MSG) {
            throw new MongoException(\sprintf('Unexpected MongoDB opCode %d', $opCode));
        }

        if ($expectedResponseTo !== null && $responseTo !== $expectedResponseTo) {
            throw new MongoException(
                \sprintf('Unexpected responseTo %d, expected %d', $responseTo, $expectedResponseTo),
            );
        }

        if ($total < self::HEADER_SIZE + 5) {
            throw new MongoException('MongoDB message body is truncated');
        }

        $flags = self::readUint32($rest, 0);

        if (($flags & self::FLAG_MORE_TO_COME) !== 0) {
            throw new MongoException('OP_MSG moreToCome responses are not supported');
        }

        if (($flags & self::FLAG_CHECKSUM_PRESENT) !== 0) {
            throw new MongoException('OP_MSG checksummed responses are not supported');
        }

        if (($flags & ~3) !== 0) {
            throw new MongoException(\sprintf('Unsupported OP_MSG flag bits 0x%08X', $flags));
        }

        $offset = 4;
        $document = null;

        while ($offset < $restLength) {
            $kind = \ord($rest[$offset]);
            $offset++;

            if ($kind === self::SECTION_KIND_DOCUMENT_SEQUENCE) {
                throw new MongoException('OP_MSG section kind 1 is not supported');
            }

            if ($kind !== self::SECTION_KIND_BODY) {
                throw new MongoException(\sprintf('Unsupported OP_MSG section kind %d', $kind));
            }

            if ($offset + 4 > $restLength) {
                throw new MongoException('Truncated OP_MSG body section');
            }

            $documentLength = self::readUint32($rest, $offset);

            if ($documentLength < 5 || $offset + $documentLength > $restLength) {
                throw new MongoException('Invalid BSON document length in OP_MSG section');
            }

            $decoded = Decoder::decodeDocumentAt($rest, $offset, $documentLength);
            $offset += $documentLength;

            if ($document === null) {
                $document = $decoded;
            } else {
                foreach ($decoded as $key => $value) {
                    $document[$key] = $value;
                }
            }
        }

        if ($document === null) {
            throw new MongoException('OP_MSG response has no body section');
        }

        return $document;
    }

    private static function readUint32(string $bytes, int $offset): int
    {
        if ($offset + 4 > \strlen($bytes)) {
            throw new MongoException('Failed to decode MongoDB message field');
        }

        $value = \unpack('V', $bytes, $offset);

        if (!\is_array($value)) {
            throw new MongoException('Failed to decode MongoDB message field');
        }

        return (int) ($value[1] ?? 0);
    }
}
