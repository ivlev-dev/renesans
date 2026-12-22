<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final class X509
{
    public static function derFromPem(string $pem): string
    {
        if (\preg_match('/-----BEGIN CERTIFICATE-----\s*(.+?)\s*-----END CERTIFICATE-----/s', $pem, $matches) !== 1) {
            throw new QuicException('Invalid PEM certificate');
        }

        $base64 = \preg_replace('/\s+/', '', $matches[1]);

        if (!\is_string($base64)) {
            throw new QuicException('Invalid PEM certificate');
        }

        $der = \base64_decode($base64, true);

        if ($der === false || $der === '') {
            throw new QuicException('Invalid PEM certificate');
        }

        return $der;
    }

    public static function pemFromDer(string $der): string
    {
        if ($der === '') {
            throw new QuicException('Empty DER certificate');
        }

        return "-----BEGIN CERTIFICATE-----\n"
            . \chunk_split(\base64_encode($der), 64, "\n")
            . "-----END CERTIFICATE-----\n";
    }
}
