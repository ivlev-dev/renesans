<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final class X509
{
    private const int CACHE_LIMIT = 16;

    /** @var array<string, string> */
    private static array $derCache = [];

    /** @var array<string, list<string>> */
    private static array $derListCache = [];

    public static function derFromPem(string $pem): string
    {
        if (isset(self::$derCache[$pem])) {
            return self::$derCache[$pem];
        }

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

        if (\count(self::$derCache) >= self::CACHE_LIMIT) {
            self::$derCache = [];
        }

        self::$derCache[$pem] = $der;

        return $der;
    }

    /**
     * @return list<string>
     */
    public static function dersFromPem(string $pem): array
    {
        if (isset(self::$derListCache[$pem])) {
            return self::$derListCache[$pem];
        }

        if (\preg_match_all('/-----BEGIN CERTIFICATE-----\s*(.+?)\s*-----END CERTIFICATE-----/s', $pem, $matches) === 0) {
            throw new QuicException('Invalid PEM certificate');
        }

        $ders = [];

        foreach ($matches[1] as $block) {
            $base64 = \preg_replace('/\s+/', '', $block);

            if (!\is_string($base64)) {
                throw new QuicException('Invalid PEM certificate');
            }

            $der = \base64_decode($base64, true);

            if ($der === false || $der === '') {
                throw new QuicException('Invalid PEM certificate');
            }

            $ders[] = $der;
        }

        if (\count(self::$derListCache) >= self::CACHE_LIMIT) {
            self::$derListCache = [];
        }

        self::$derListCache[$pem] = $ders;

        return $ders;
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
