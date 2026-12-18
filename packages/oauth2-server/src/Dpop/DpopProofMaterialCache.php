<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Dpop;

use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Key\KeyInterface;

final class DpopProofMaterialCache
{
    private const LIMIT = 64;

    /**
     * @var array<string, array{algorithm: Algorithm, jkt: string, key: KeyInterface, jwk: array<string, mixed>}>
     */
    private static array $entries = [];

    /**
     * @return array{algorithm: Algorithm, jkt: string, key: KeyInterface, jwk: array<string, mixed>}|null
     */
    public static function get(string $headerSegment): ?array
    {
        return self::$entries[$headerSegment] ?? null;
    }

    /**
     * @param array{algorithm: Algorithm, jkt: string, key: KeyInterface, jwk: array<string, mixed>} $material
     */
    public static function put(string $headerSegment, array $material): void
    {
        if (count(self::$entries) >= self::LIMIT && !isset(self::$entries[$headerSegment])) {
            $oldest = array_key_first(self::$entries);
            unset(self::$entries[$oldest]);
        }

        self::$entries[$headerSegment] = $material;
    }
}
