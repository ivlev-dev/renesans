<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Hpack\HpackHuffman;

final class QPackHuffman
{
    public const int EOS = 256;

    public static function encode(string $data): string
    {
        return HpackHuffman::encode($data);
    }

    public static function decode(string $data): string
    {
        try {
            return HpackHuffman::decode($data);
        } catch (CompressionException $exception) {
            throw new Http3Exception($exception->getMessage(), 0, $exception);
        }
    }

    public static function decodeSlice(string $data, int $offset, int $length): string
    {
        try {
            return HpackHuffman::decodeSlice($data, $offset, $length);
        } catch (CompressionException $exception) {
            throw new Http3Exception($exception->getMessage(), 0, $exception);
        }
    }
}
