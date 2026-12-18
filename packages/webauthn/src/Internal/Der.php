<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Internal;

final class Der
{
    private const OID_EC_PUBLIC_KEY = "\x06\x07\x2a\x86\x48\xce\x3d\x02\x01";

    private const OID_RSA_ENCRYPTION = "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01";

    private const OID_ED25519 = "\x06\x03\x2b\x65\x70";

    private const OID_CURVE_P256 = "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07";

    private const OID_CURVE_P384 = "\x06\x05\x2b\x81\x04\x00\x22";

    private const OID_CURVE_P521 = "\x06\x05\x2b\x81\x04\x00\x23";

    public static function ecPublicKeyPem(int $curve, string $point): string
    {
        $curveOid = match ($curve) {
            1 => self::OID_CURVE_P256,
            2 => self::OID_CURVE_P384,
            3 => self::OID_CURVE_P521,
            default => throw new \InvalidArgumentException('Unsupported EC curve identifier.'),
        };

        $algorithm = self::sequence(self::OID_EC_PUBLIC_KEY, $curveOid);
        $spki = self::sequence($algorithm, self::bitString($point));

        return self::publicKeyPem($spki);
    }

    public static function rsaPublicKeyPem(string $modulus, string $exponent): string
    {
        $algorithm = self::sequence(self::OID_RSA_ENCRYPTION, "\x05\x00");
        $key = self::sequence(self::integer($modulus), self::integer($exponent));
        $spki = self::sequence($algorithm, self::bitString($key));

        return self::publicKeyPem($spki);
    }

    public static function ed25519PublicKeyPem(string $publicKey): string
    {
        $algorithm = self::sequence(self::OID_ED25519);
        $spki = self::sequence($algorithm, self::bitString($publicKey));

        return self::publicKeyPem($spki);
    }

    public static function certificatePem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END CERTIFICATE-----\n";
    }

    public static function integer(string $unsignedBytes): string
    {
        $bytes = ltrim($unsignedBytes, "\x00");

        if ($bytes === '') {
            $bytes = "\x00";
        } elseif ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return self::element(0x02, $bytes);
    }

    private static function publicKeyPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function sequence(string ...$items): string
    {
        return self::element(0x30, implode('', $items));
    }

    private static function bitString(string $bytes): string
    {
        return self::element(0x03, "\x00" . $bytes);
    }

    private static function element(int $tag, string $content): string
    {
        return pack('C', $tag) . self::length(strlen($content)) . $content;
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return pack('C', $length);
        }

        $bytes = ltrim(pack('N', $length), "\x00");

        return pack('C', 0x80 | strlen($bytes)) . $bytes;
    }
}
