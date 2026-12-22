<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Renesans\Quic\QuicException;

final class X500Name
{
    public static function hasRdns(string $nameDer): bool
    {
        return self::parse($nameDer) !== [];
    }

    public static function equals(string $leftDer, string $rightDer): bool
    {
        if ($leftDer === $rightDer) {
            return true;
        }

        $left = self::parse($leftDer);
        $right = self::parse($rightDer);

        return $left !== [] && $left === $right;
    }

    public static function isSubtree(string $constraintDer, string $nameDer): bool
    {
        $constraint = self::parse($constraintDer);
        $name = self::parse($nameDer);

        if (\count($constraint) > \count($name)) {
            return false;
        }

        foreach ($constraint as $index => $rdn) {
            if (($name[$index] ?? null) !== $rdn) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function parse(string $nameDer): array
    {
        try {
            $offset = 0;
            $root = Der::read($nameDer, $offset);

            if ($root['tag'] !== 0x30) {
                return [];
            }

            $rdns = [];

            foreach (Der::children($root['value']) as $rdn) {
                if ($rdn['tag'] !== 0x31 && $rdn['tag'] !== 0x30) {
                    continue;
                }

                $attributes = [];

                foreach (Der::children($rdn['value']) as $attribute) {
                    if ($attribute['tag'] !== 0x30) {
                        continue;
                    }

                    $parts = Der::children($attribute['value']);

                    if (\count($parts) < 2 || $parts[0]['tag'] !== 0x06) {
                        continue;
                    }

                    $attributes[] = Der::oidHex($parts[0]['value']) . '=' . \bin2hex($parts[1]['value']);
                }

                \sort($attributes);
                $rdns[] = \implode('+', $attributes);
            }

            return $rdns;
        } catch (QuicException) {
            return [];
        }
    }
}
