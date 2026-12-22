<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\Crypto\Hkdf;
use Renesans\Quic\Crypto\PacketKeys;
use Renesans\Quic\QuicException;

/**
 * TLS 1.3 key schedule for TLS_AES_128_GCM_SHA256 (RFC 8446 Section 7.1),
 * with QUIC packet key labels (RFC 9001 Section 5.1).
 */
final class Tls13KeySchedule
{
    public const int HASH_LENGTH = 32;
    private const string HASH_ALGORITHM = 'sha256';

    public static function emptyHash(): string
    {
        return \hash(self::HASH_ALGORITHM, '', true);
    }

    public static function transcriptHash(string ...$handshakeMessages): string
    {
        return \hash(self::HASH_ALGORITHM, \implode('', $handshakeMessages), true);
    }

    public static function earlySecret(?string $psk = null): string
    {
        $ikm = $psk ?? \str_repeat("\0", self::HASH_LENGTH);
        $zeros = \str_repeat("\0", self::HASH_LENGTH);

        return Hkdf::extract($zeros, $ikm);
    }

    public static function deriveSecret(string $secret, string $label, string $transcriptHash): string
    {
        if (\strlen($transcriptHash) !== self::HASH_LENGTH) {
            throw new QuicException('TLS 1.3 transcript hash must be 32 bytes');
        }

        return Hkdf::expandLabel($secret, $label, $transcriptHash, self::HASH_LENGTH);
    }

    public static function handshakeSecret(string $earlySecret, string $sharedSecret): string
    {
        $derived = self::deriveSecret($earlySecret, 'derived', self::emptyHash());

        return Hkdf::extract($derived, $sharedSecret);
    }

    public static function clientHandshakeTrafficSecret(string $handshakeSecret, string $transcriptHash): string
    {
        return self::deriveSecret($handshakeSecret, 'c hs traffic', $transcriptHash);
    }

    public static function serverHandshakeTrafficSecret(string $handshakeSecret, string $transcriptHash): string
    {
        return self::deriveSecret($handshakeSecret, 's hs traffic', $transcriptHash);
    }

    public static function masterSecret(string $handshakeSecret): string
    {
        $derived = self::deriveSecret($handshakeSecret, 'derived', self::emptyHash());

        return Hkdf::extract($derived, \str_repeat("\0", self::HASH_LENGTH));
    }

    public static function clientApplicationTrafficSecret(string $masterSecret, string $transcriptHash): string
    {
        return self::deriveSecret($masterSecret, 'c ap traffic', $transcriptHash);
    }

    public static function serverApplicationTrafficSecret(string $masterSecret, string $transcriptHash): string
    {
        return self::deriveSecret($masterSecret, 's ap traffic', $transcriptHash);
    }

    public static function finishedKey(string $trafficSecret): string
    {
        return Hkdf::expandLabel($trafficSecret, 'finished', '', self::HASH_LENGTH);
    }

    public static function finishedVerifyData(string $trafficSecret, string $transcriptHash): string
    {
        if (\strlen($transcriptHash) !== self::HASH_LENGTH) {
            throw new QuicException('TLS 1.3 transcript hash must be 32 bytes');
        }

        return \hash_hmac(self::HASH_ALGORITHM, $transcriptHash, self::finishedKey($trafficSecret), true);
    }

    public static function verifyFinished(string $trafficSecret, string $transcriptHash, string $verifyData): bool
    {
        return \hash_equals(self::finishedVerifyData($trafficSecret, $transcriptHash), $verifyData);
    }

    public static function resumptionMasterSecret(string $masterSecret, string $transcriptHash): string
    {
        return self::deriveSecret($masterSecret, 'res master', $transcriptHash);
    }

    public static function resumptionPsk(string $resumptionMasterSecret, string $ticketNonce): string
    {
        return Hkdf::expandLabel($resumptionMasterSecret, 'resumption', $ticketNonce, self::HASH_LENGTH);
    }

    public static function binderKey(string $psk): string
    {
        return self::deriveSecret(self::earlySecret($psk), 'res binder', self::emptyHash());
    }

    public static function binder(string $psk, string $truncatedClientHello): string
    {
        $finishedKey = Hkdf::expandLabel(self::binderKey($psk), 'finished', '', self::HASH_LENGTH);

        return \hash_hmac(self::HASH_ALGORITHM, \hash(self::HASH_ALGORITHM, $truncatedClientHello, true), $finishedKey, true);
    }

    public static function earlyTrafficSecret(string $psk, string $clientHelloHash): string
    {
        return self::deriveSecret(self::earlySecret($psk), 'c e traffic', $clientHelloHash);
    }

    public static function nextTrafficSecret(string $trafficSecret): string
    {
        return Hkdf::expandLabel($trafficSecret, 'traffic upd', '', self::HASH_LENGTH);
    }

    public static function packetKeys(string $trafficSecret): PacketKeys
    {
        return new PacketKeys(
            Hkdf::expandLabel($trafficSecret, 'quic key', '', 16),
            Hkdf::expandLabel($trafficSecret, 'quic iv', '', 12),
            Hkdf::expandLabel($trafficSecret, 'quic hp', '', 16),
        );
    }
}
