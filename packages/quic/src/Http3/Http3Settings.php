<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

final class Http3Settings
{
    /**
     * @param array<int, int> $settings
     */
    public static function encode(array $settings): string
    {
        \ksort($settings, \SORT_NUMERIC);
        $bytes = '';

        foreach ($settings as $id => $value) {
            $bytes .= VarInt::encode($id) . VarInt::encode($value);
        }

        return $bytes;
    }

    /**
     * @return array<int, int>
     */
    public static function decode(string $payload): array
    {
        $settings = [];
        $offset = 0;
        $length = \strlen($payload);

        while ($offset < $length) {
            try {
                $id = VarInt::decode($payload, $offset);
                $value = VarInt::decode($payload, $offset);
            } catch (QuicException $exception) {
                throw new Http3Exception('Malformed HTTP/3 SETTINGS frame', 0, $exception, Http3ErrorCode::H3_FRAME_ERROR, null);
            }

            if (isset($settings[$id])) {
                throw new Http3Exception('Duplicate HTTP/3 setting: ' . $id, 0, null, Http3ErrorCode::H3_SETTINGS_ERROR);
            }

            self::validate($id, $value);
            $settings[$id] = $value;
        }

        return $settings;
    }

    private static function validate(int $id, int $value): void
    {
        if (\in_array($id, [
            Http3Setting::ENABLE_CONNECT_PROTOCOL,
            Http3Setting::H3_DATAGRAM,
            Http3Setting::WT_ENABLED,
        ], true) && $value > 1) {
            throw new Http3Exception('Invalid HTTP/3 boolean setting: ' . $id, 0, null, Http3ErrorCode::H3_SETTINGS_ERROR);
        }
    }
}
