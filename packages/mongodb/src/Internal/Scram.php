<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Internal;

use Renesans\MongoDb\Exception\MongoException;

/**
 * @internal
 */
final class Scram
{
    public const MECHANISM = 'SCRAM-SHA-256';

    private const KEY_LENGTH = 32;

    public static function escapeUsername(string $username): string
    {
        return \str_replace(['=', ','], ['=3D', '=2C'], $username);
    }

    public static function generateNonce(int $bytes = 24): string
    {
        if ($bytes < 8) {
            throw new \InvalidArgumentException('SCRAM nonce must be at least 8 bytes');
        }

        return \base64_encode(\random_bytes($bytes));
    }

    public static function clientFirstMessageBare(string $username, string $nonce): string
    {
        self::validateNonce($nonce);

        return 'n=' . self::escapeUsername($username) . ',r=' . $nonce;
    }

    public static function clientFirstMessage(string $username, string $nonce): string
    {
        return 'n,,' . self::clientFirstMessageBare($username, $nonce);
    }

    /**
     * @return array{nonce: string, salt: string, iterations: int}
     */
    public static function parseServerFirstMessage(string $message): array
    {
        $attributes = self::parseAttributes($message);

        if (isset($attributes['m'])) {
            throw new MongoException('SCRAM server requires unsupported mandatory extension');
        }

        if (isset($attributes['e']) || isset($attributes['v'])) {
            throw new MongoException('Unexpected SCRAM error in server-first message');
        }

        $nonce = $attributes['r'] ?? '';
        $saltBase64 = $attributes['s'] ?? '';
        $iterationsRaw = $attributes['i'] ?? '';

        if ($nonce === '' || $saltBase64 === '' || $iterationsRaw === '') {
            throw new MongoException('SCRAM server-first message is missing required attributes');
        }

        if (\preg_match('/^[1-9][0-9]*$/', $iterationsRaw) !== 1) {
            throw new MongoException('SCRAM iteration count must be a positive integer');
        }

        $iterations = (int) $iterationsRaw;

        if ($iterations < 1 || $iterations > 10_000_000) {
            throw new MongoException('SCRAM iteration count is out of range');
        }

        $salt = \base64_decode($saltBase64, true);

        if ($salt === false || $salt === '') {
            throw new MongoException('SCRAM salt is not valid base64');
        }

        return [
            'nonce' => $nonce,
            'salt' => $salt,
            'iterations' => $iterations,
        ];
    }

    public static function clientFinalMessageWithoutProof(string $combinedNonce): string
    {
        self::validateNonce($combinedNonce);

        return 'c=' . \base64_encode('n,,') . ',r=' . $combinedNonce;
    }

    public static function saltedPassword(string $password, string $salt, int $iterations): string
    {
        if ($iterations < 1) {
            throw new MongoException('SCRAM iteration count must be positive');
        }

        return \hash_pbkdf2('sha256', $password, $salt, $iterations, self::KEY_LENGTH, true);
    }

    public static function clientKey(string $saltedPassword): string
    {
        return \hash_hmac('sha256', 'Client Key', $saltedPassword, true);
    }

    public static function storedKey(string $clientKey): string
    {
        return \hash('sha256', $clientKey, true);
    }

    public static function serverKey(string $saltedPassword): string
    {
        return \hash_hmac('sha256', 'Server Key', $saltedPassword, true);
    }

    public static function clientSignature(string $storedKey, string $authMessage): string
    {
        return \hash_hmac('sha256', $authMessage, $storedKey, true);
    }

    public static function serverSignature(string $serverKey, string $authMessage): string
    {
        return \hash_hmac('sha256', $authMessage, $serverKey, true);
    }

    public static function xor(string $left, string $right): string
    {
        if (\strlen($left) !== \strlen($right)) {
            throw new MongoException('SCRAM xor operands must have equal length');
        }

        return $left ^ $right;
    }

    public static function clientProof(string $password, string $salt, int $iterations, string $authMessage): string
    {
        $salted = self::saltedPassword($password, $salt, $iterations);
        $clientKey = self::clientKey($salted);
        $storedKey = self::storedKey($clientKey);
        $signature = self::clientSignature($storedKey, $authMessage);

        return self::xor($clientKey, $signature);
    }

    public static function expectedServerSignature(string $password, string $salt, int $iterations, string $authMessage): string
    {
        $salted = self::saltedPassword($password, $salt, $iterations);

        return self::serverSignature(self::serverKey($salted), $authMessage);
    }

    public static function verifyServerFinalMessage(string $message, string $expectedSignature): void
    {
        $attributes = self::parseAttributes($message);

        if (isset($attributes['e'])) {
            throw new MongoException('SCRAM server error: ' . $attributes['e']);
        }

        $verifier = $attributes['v'] ?? '';

        if ($verifier === '') {
            throw new MongoException('SCRAM server-final message is missing verifier');
        }

        $decoded = \base64_decode($verifier, true);

        if ($decoded === false || !\hash_equals($expectedSignature, $decoded)) {
            throw new MongoException('SCRAM server signature verification failed');
        }
    }

    /**
     * @return array<string, string>
     */
    private static function parseAttributes(string $message): array
    {
        if ($message === '') {
            throw new MongoException('SCRAM message is empty');
        }

        $attributes = [];

        foreach (\explode(',', $message) as $part) {
            $separator = \strpos($part, '=');

            if ($separator === false || $separator === 0) {
                throw new MongoException('Malformed SCRAM attribute');
            }

            $key = \substr($part, 0, $separator);
            $value = \substr($part, $separator + 1);

            if (\strlen($key) !== 1) {
                throw new MongoException('Malformed SCRAM attribute name');
            }

            if (\array_key_exists($key, $attributes)) {
                throw new MongoException('Duplicate SCRAM attribute: ' . $key);
            }

            $attributes[$key] = $value;
        }

        return $attributes;
    }

    private static function validateNonce(string $nonce): void
    {
        if ($nonce === '' || \str_contains($nonce, ',')) {
            throw new MongoException('SCRAM nonce must be non-empty and must not contain commas');
        }
    }
}
