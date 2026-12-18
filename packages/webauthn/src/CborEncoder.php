<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

final class CborEncoder
{
    private const ASCII = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x20\x21\x22\x23\x24\x25\x26\x27\x28\x29\x2a\x2b\x2c\x2d\x2e\x2f\x30\x31\x32\x33\x34\x35\x36\x37\x38\x39\x3a\x3b\x3c\x3d\x3e\x3f\x40\x41\x42\x43\x44\x45\x46\x47\x48\x49\x4a\x4b\x4c\x4d\x4e\x4f\x50\x51\x52\x53\x54\x55\x56\x57\x58\x59\x5a\x5b\x5c\x5d\x5e\x5f\x60\x61\x62\x63\x64\x65\x66\x67\x68\x69\x6a\x6b\x6c\x6d\x6e\x6f\x70\x71\x72\x73\x74\x75\x76\x77\x78\x79\x7a\x7b\x7c\x7d\x7e\x7f";

    public function encode(mixed $value): string
    {
        if (is_int($value)) {
            return $this->encodeInteger($value);
        }

        if (is_string($value)) {
            return $this->encodeText($value);
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new CborException('CBOR cannot encode non-finite floats.');
            }

            return "\xfb" . pack('E', $value);
        }

        if (is_bool($value)) {
            return $value ? "\xf5" : "\xf4";
        }

        if ($value === null) {
            return "\xf6";
        }

        if ($value instanceof CborByteString) {
            return $this->prefix(2, strlen($value->value)) . $value->value;
        }

        if ($value instanceof CborTaggedValue) {
            if ($value->tag < 0) {
                throw new CborException('CBOR tag must be non-negative.');
            }

            return $this->prefix(6, $value->tag) . $this->encode($value->value);
        }

        if ($value instanceof CborMap) {
            return $this->encodeMap($value->entries);
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                return $this->encodeArray($value);
            }

            return $this->encodeMap($value);
        }

        throw new CborException('Unsupported value for CBOR encoding: ' . get_debug_type($value) . '.');
    }

    private function encodeInteger(int $value): string
    {
        if ($value >= 0) {
            return $this->prefix(0, $value);
        }

        return $this->prefix(1, ~$value);
    }

    private function encodeText(string $value): string
    {
        if (strspn($value, self::ASCII) !== strlen($value) && preg_match('//u', $value) !== 1) {
            throw new CborException('CBOR text string must be valid UTF-8.');
        }

        return $this->prefix(3, strlen($value)) . $value;
    }

    /**
     * @param list<mixed> $values
     */
    private function encodeArray(array $values): string
    {
        $encoded = $this->prefix(4, count($values));

        foreach ($values as $value) {
            $encoded .= $this->encode($value);
        }

        return $encoded;
    }

    /**
     * @param array<int|string, mixed> $entries
     */
    private function encodeMap(array $entries): string
    {
        $encoded = $this->prefix(5, count($entries));

        foreach ($entries as $key => $value) {
            if (is_int($key)) {
                $encoded .= $this->encodeInteger($key);
            } else {
                $encoded .= $this->encodeText($key);
            }

            $encoded .= $this->encode($value);
        }

        return $encoded;
    }

    private function prefix(int $major, int $value): string
    {
        if ($value < 0) {
            throw new CborException('CBOR length and tag values must be non-negative.');
        }

        $base = $major << 5;

        if ($value < 24) {
            return pack('C', $base | $value);
        }

        if ($value <= 0xff) {
            return pack('C', $base | 24) . pack('C', $value);
        }

        if ($value <= 0xffff) {
            return pack('C', $base | 25) . pack('n', $value);
        }

        if ($value <= 0xffffffff) {
            return pack('C', $base | 26) . pack('N', $value);
        }

        return pack('C', $base | 27) . pack('J', $value);
    }
}
