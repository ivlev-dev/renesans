<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Internal;

use Renesans\Database\Exception\ConnectionException;

final class Scram
{
    public const MAX_ITERATIONS = 1_000_000;

    private readonly string $clientNonce;

    private readonly string $clientFirstBare;

    private ?string $expectedServerSignature = null;

    public function __construct(
        private readonly string $username,
        private readonly string $password,
        ?string $clientNonce = null,
    ) {
        $this->clientNonce = $clientNonce ?? \base64_encode(\random_bytes(18));

        if ($this->clientNonce === '' || \str_contains($this->clientNonce, ',')) {
            throw new \InvalidArgumentException('Invalid SCRAM client nonce');
        }

        $this->clientFirstBare = 'n=' . self::escapeUsername($this->username) . ',r=' . $this->clientNonce;
    }

    public static function escapeUsername(string $username): string
    {
        return \str_replace(['=', ','], ['=3D', '=2C'], $username);
    }

    public function clientFirstMessage(): string
    {
        return 'n,,' . $this->clientFirstBare;
    }

    public function handleServerFirst(string $serverFirst): string
    {
        if ($this->expectedServerSignature !== null) {
            throw new ConnectionException('SCRAM server-first message was already processed');
        }

        $attributes = self::parseAttributes($serverFirst);

        if (isset($attributes['m'])) {
            throw new ConnectionException('Unsupported SCRAM mandatory extension');
        }

        $serverNonce = $attributes['r'] ?? null;
        $saltEncoded = $attributes['s'] ?? null;
        $iterationsRaw = $attributes['i'] ?? null;

        if ($serverNonce === null || $saltEncoded === null || $iterationsRaw === null) {
            throw new ConnectionException('Malformed SCRAM server-first message');
        }

        if (
            !\str_starts_with($serverNonce, $this->clientNonce)
            || \strlen($serverNonce) <= \strlen($this->clientNonce)
        ) {
            throw new ConnectionException('SCRAM server nonce does not match client nonce');
        }

        if ($iterationsRaw === '' || \preg_match('/^[0-9]+$/', $iterationsRaw) !== 1) {
            throw new ConnectionException('Malformed SCRAM iteration count');
        }

        $iterations = (int) $iterationsRaw;

        if ($iterations < 1 || $iterations > self::MAX_ITERATIONS) {
            throw new ConnectionException('Invalid SCRAM iteration count');
        }

        $salt = \base64_decode($saltEncoded, true);

        if ($salt === false) {
            throw new ConnectionException('Malformed SCRAM salt');
        }

        $finalWithoutProof = 'c=' . \base64_encode('n,,') . ',r=' . $serverNonce;
        $authMessage = $this->clientFirstBare . ',' . $serverFirst . ',' . $finalWithoutProof;

        $saltedPassword = \hash_pbkdf2('sha256', $this->password, $salt, $iterations, 32, true);
        $clientKey = \hash_hmac('sha256', 'Client Key', $saltedPassword, true);
        $storedKey = \hash('sha256', $clientKey, true);
        $clientSignature = \hash_hmac('sha256', $authMessage, $storedKey, true);
        $clientProof = $clientKey ^ $clientSignature;
        $serverKey = \hash_hmac('sha256', 'Server Key', $saltedPassword, true);
        $this->expectedServerSignature = \hash_hmac('sha256', $authMessage, $serverKey, true);

        return $finalWithoutProof . ',p=' . \base64_encode($clientProof);
    }

    public function verifyServerFinal(string $serverFinal): void
    {
        if ($this->expectedServerSignature === null) {
            throw new ConnectionException('Unexpected SCRAM server-final message');
        }

        $attributes = self::parseAttributes($serverFinal);

        if (isset($attributes['e'])) {
            throw new ConnectionException('SCRAM authentication failed: ' . $attributes['e']);
        }

        $verifierEncoded = $attributes['v'] ?? null;

        if ($verifierEncoded === null) {
            throw new ConnectionException('Malformed SCRAM server-final message');
        }

        $verifier = \base64_decode($verifierEncoded, true);

        if ($verifier === false || !\hash_equals($this->expectedServerSignature, $verifier)) {
            throw new ConnectionException('SCRAM server signature verification failed');
        }
    }

    /**
     * @return array<string, string>
     */
    private static function parseAttributes(string $message): array
    {
        $attributes = [];

        foreach (\explode(',', $message) as $part) {
            if (\strlen($part) < 2 || $part[1] !== '=') {
                throw new ConnectionException('Malformed SCRAM message');
            }

            $attributes[$part[0]] = \substr($part, 2);
        }

        return $attributes;
    }
}
