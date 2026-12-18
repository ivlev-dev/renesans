<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Internal;

/**
 * @internal
 */
final class Handshake
{
    public const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    public static function acceptKey(string $key): string
    {
        return \base64_encode(\sha1($key . self::GUID, true));
    }

    public static function isValidKey(string $key): bool
    {
        $key = \trim($key);

        if ($key === '' || \strlen($key) > 64) {
            return false;
        }

        $decoded = \base64_decode($key, true);

        if ($decoded === false || \strlen($decoded) !== 16) {
            return false;
        }

        return \base64_encode($decoded) === $key;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    public static function tokens(array $values): array
    {
        $tokens = [];

        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new \InvalidArgumentException('Header values must be strings');
            }

            foreach (\explode(',', $value) as $part) {
                $token = \strtolower(\trim($part));

                if ($token !== '' && !\in_array($token, $tokens, true)) {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    public static function hasToken(array $values, string $token): bool
    {
        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new \InvalidArgumentException('Header values must be strings');
            }
        }

        $needle = \strtolower($token);

        foreach ($values as $value) {
            foreach (\explode(',', $value) as $part) {
                if (\strtolower(\trim($part)) === $needle) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    public static function protocols(array $values): array
    {
        $protocols = [];

        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new \InvalidArgumentException('Header values must be strings');
            }

            foreach (\explode(',', $value) as $part) {
                $protocol = \trim($part);

                if ($protocol !== '' && !\in_array($protocol, $protocols, true)) {
                    $protocols[] = $protocol;
                }
            }
        }

        return $protocols;
    }

    /**
     * @param list<string> $offered
     * @param list<string> $supported
     */
    public static function selectProtocol(array $offered, array $supported): ?string
    {
        if ($offered === [] || $supported === []) {
            return null;
        }

        foreach ($offered as $protocol) {
            if (\in_array($protocol, $supported, true)) {
                return $protocol;
            }
        }

        return null;
    }
}
