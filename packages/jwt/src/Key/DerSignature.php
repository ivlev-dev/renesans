<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Exception\SignatureException;

final class DerSignature
{
    public static function rawToDer(string $raw, int $partLength): string
    {
        if ($partLength <= 0 || strlen($raw) !== $partLength * 2) {
            throw new SignatureException('Invalid raw ECDSA signature length');
        }

        $r = substr($raw, 0, $partLength);
        $s = substr($raw, $partLength, $partLength);

        return Asn1::sequence(Asn1::integer($r) . Asn1::integer($s));
    }

    public static function derToRaw(string $der, int $partLength): string
    {
        if ($partLength <= 0) {
            throw new SignatureException('Invalid ECDSA signature part length');
        }

        try {
            $offset = 0;
            $sequence = Asn1::readTlv($der, $offset);
        } catch (JwtException $exception) {
            throw new SignatureException('Invalid DER ECDSA signature', 0, $exception);
        }

        if ($sequence['tag'] !== 0x30 || $offset !== strlen($der)) {
            throw new SignatureException('Invalid DER ECDSA signature');
        }

        try {
            $children = Asn1::children($sequence['value']);
        } catch (JwtException $exception) {
            throw new SignatureException('Invalid DER ECDSA signature', 0, $exception);
        }

        if (count($children) !== 2) {
            throw new SignatureException('DER ECDSA signature must contain two integers');
        }

        $parts = [];

        foreach ($children as $child) {
            if ($child['tag'] !== 0x02 || $child['value'] === '') {
                throw new SignatureException('DER ECDSA signature component must be a positive integer');
            }

            if ((ord($child['value'][0]) & 0x80) !== 0) {
                throw new SignatureException('Negative DER ECDSA signature component');
            }

            $value = ltrim($child['value'], "\x00");

            if ($value === '') {
                throw new SignatureException('Zero DER ECDSA signature component');
            }

            if (strlen($value) > $partLength) {
                throw new SignatureException('DER ECDSA signature component is too long');
            }

            $parts[] = str_pad($value, $partLength, "\x00", STR_PAD_LEFT);
        }

        return $parts[0] . $parts[1];
    }
}
