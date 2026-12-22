<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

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
            $id = VarInt::decode($payload, $offset);
            $value = VarInt::decode($payload, $offset);

            if (isset($settings[$id])) {
                throw new Http3Exception('Duplicate HTTP/3 setting: ' . $id);
            }

            $settings[$id] = $value;
        }

        return $settings;
    }
}
