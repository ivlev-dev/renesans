<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

/**
 * Builds DER-encoded OCSPRequest structures (RFC 6960) using SHA-1 CertIDs.
 */
final class OcspRequest
{
    private const string SHA1_OID_HEX = '2b0e03021a';

    public static function build(CertificateData $issuer, CertificateData $leaf): string
    {
        $nameHash = \sha1($issuer->subjectDer, true);
        $keyHash = \sha1($issuer->publicKeyBits, true);
        $serialBytes = self::serialToDerIntegerBytes(self::normalizedSerial($leaf->parsed));
        $sha1Algorithm = self::der(
            0x30,
            self::der(0x06, (string) \hex2bin(self::SHA1_OID_HEX)) . self::der(0x05, ''),
        );
        $certId = self::der(
            0x30,
            $sha1Algorithm
            . self::der(0x04, $nameHash)
            . self::der(0x04, $keyHash)
            . self::der(0x02, $serialBytes),
        );
        $request = self::der(0x30, $certId);
        $requestList = self::der(0x30, $request);
        $tbsRequest = self::der(0x30, $requestList);

        return self::der(0x30, $tbsRequest);
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private static function normalizedSerial(array $parsed): string
    {
        $serial = $parsed['serialNumberHex'] ?? '';
        $hex = \strtolower(\is_string($serial) ? $serial : '');
        $hex = \ltrim($hex, '0');

        return $hex === '' ? '0' : $hex;
    }

    private static function serialToDerIntegerBytes(string $normalizedHex): string
    {
        $hex = \strlen($normalizedHex) % 2 === 0 ? $normalizedHex : '0' . $normalizedHex;
        $bytes = \hex2bin($hex);

        if ($bytes === false) {
            $bytes = "\x00";
        }

        $bytes = \ltrim($bytes, "\x00");

        if ($bytes === '') {
            $bytes = "\x00";
        }

        if ((\ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return $bytes;
    }

    private static function der(int $tag, string $value): string
    {
        $length = \strlen($value);

        if ($length < 128) {
            return \pack('C', $tag) . \pack('C', $length) . $value;
        }

        $lengthBytes = \ltrim(\pack('N', $length), "\0");

        return \pack('C', $tag) . \pack('C', 0x80 | \strlen($lengthBytes)) . $lengthBytes . $value;
    }
}
