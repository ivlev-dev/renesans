<?php

declare(strict_types=1);

namespace Renesans\Jwt\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Jwt\Exception\InvalidTokenException;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Exception\RevokedTokenException;
use Renesans\Jwt\InMemoryJwtRevocation;
use Renesans\Jwt\Jwt;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\HmacKey;

final class RevocationTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private const EXP = 4_000_000_000;

    #[Test]
    public function revokesAndRejectsTokenByJti(): void
    {
        $now = 1_700_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $revocation = new InMemoryJwtRevocation($clock);
        $key = new HmacKey(self::SECRET);
        $manager = new JwtManager($key, new JwtOptions(clock: $clock), $revocation);

        $token = $manager->issue(['sub' => 'u', 'jti' => 'id-1', 'exp' => $now + 100]);
        $jwt = $manager->validate($token);
        self::assertSame($token, $jwt->raw());

        $revocation->revoke($jwt);
        self::assertSame(1, $revocation->count());

        $this->expectException(RevokedTokenException::class);
        $manager->validate($token);
    }

    #[Test]
    public function managerRevokeDelegatesToRevocation(): void
    {
        $now = 1_700_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $revocation = new InMemoryJwtRevocation($clock);
        $manager = new JwtManager(new HmacKey(self::SECRET), new JwtOptions(clock: $clock), $revocation);
        $token = $manager->issue(['jti' => 'id-1', 'exp' => $now + 50]);

        $manager->revoke($manager->validate($token));

        $this->expectException(RevokedTokenException::class);
        $manager->validate($token);
    }

    #[Test]
    public function managerRevokeWithoutRevocationThrows(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET));
        $jwt = $manager->validate($manager->issue(['jti' => 'id-1', 'exp' => self::EXP]));

        $this->expectException(JwtException::class);
        $manager->revoke($jwt);
    }

    #[Test]
    public function differentTokenWithDifferentJtiRemainsValid(): void
    {
        $now = 1_700_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $revocation = new InMemoryJwtRevocation($clock);
        $manager = new JwtManager(new HmacKey(self::SECRET), new JwtOptions(clock: $clock), $revocation);

        $tokenA = $manager->issue(['jti' => 'a', 'exp' => $now + 100]);
        $tokenB = $manager->issue(['jti' => 'b', 'exp' => $now + 100]);
        $revocation->revoke($manager->validate($tokenA));

        self::assertSame('b', $manager->validate($tokenB)->getId());
    }

    #[Test]
    public function revocationExpiresByTtlAndCleansUp(): void
    {
        $now = 1_700_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $revocation = new InMemoryJwtRevocation($clock);
        $manager = new JwtManager(new HmacKey(self::SECRET), new JwtOptions(clock: $clock), $revocation);
        $token = $manager->issue(['jti' => 'id-1', 'exp' => $now + 1000]);
        $jwt = $manager->validate($token);

        $revocation->revoke($jwt, 10);
        self::assertTrue($revocation->isRevoked($jwt));

        $now += 9;
        self::assertTrue($revocation->isRevoked($jwt));
        self::assertSame(1, $revocation->count());

        $now += 1;
        self::assertFalse($revocation->isRevoked($jwt));
        self::assertSame(0, $revocation->count());
    }

    #[Test]
    public function revocationUsesTokenExpirationWhenTtlIsNotGiven(): void
    {
        $now = 1_700_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $revocation = new InMemoryJwtRevocation($clock);
        $manager = new JwtManager(new HmacKey(self::SECRET), new JwtOptions(clock: $clock), $revocation);
        $token = $manager->issue(['jti' => 'id-1', 'exp' => $now + 20]);
        $jwt = $manager->validate($token);

        $revocation->revoke($jwt);
        self::assertTrue($revocation->isRevoked($jwt));

        $now += 20;
        self::assertFalse($revocation->isRevoked($jwt));
        self::assertSame(0, $revocation->count());
    }

    #[Test]
    public function revocationFallsBackToTokenHashWithoutJti(): void
    {
        $now = 1_700_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $revocation = new InMemoryJwtRevocation($clock);
        $manager = new JwtManager(new HmacKey(self::SECRET), new JwtOptions(clock: $clock), $revocation);

        $token = $manager->issue(['sub' => 'u', 'exp' => $now + 100]);
        $jwt = $manager->validate($token);
        self::assertNull($jwt->getId());

        $revocation->revoke($jwt);

        $this->expectException(RevokedTokenException::class);
        $manager->validate($token);
    }

    #[Test]
    public function rejectsRevokingJwtWithoutJtiOrRaw(): void
    {
        $revocation = new InMemoryJwtRevocation();
        $jwt = new Jwt(['alg' => 'HS256'], ['sub' => 'u'], 'sig');
        self::assertFalse($revocation->isRevoked($jwt));

        $this->expectException(InvalidTokenException::class);
        $revocation->revoke($jwt);
    }

    #[Test]
    public function revocationIdentifierIncludesIssuerAndAudience(): void
    {
        $now = 1_700_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $revocation = new InMemoryJwtRevocation($clock);
        $key = new HmacKey(self::SECRET);
        $manager = new JwtManager($key, new JwtOptions(clock: $clock), $revocation);
        $tokenA = $manager->issue(['jti' => 'shared', 'iss' => 'https://a.example', 'aud' => 'api-a', 'exp' => $now + 100]);
        $tokenB = $manager->issue(['jti' => 'shared', 'iss' => 'https://b.example', 'aud' => 'api-b', 'exp' => $now + 100]);

        $revocation->revoke($manager->validate($tokenA));

        $this->expectException(\Renesans\Jwt\Exception\RevokedTokenException::class);
        $manager->validate($tokenA);
    }

    #[Test]
    public function revocationKeepsDifferentIssuerAudienceTokensValid(): void
    {
        $now = 1_700_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $revocation = new InMemoryJwtRevocation($clock);
        $key = new HmacKey(self::SECRET);
        $manager = new JwtManager($key, new JwtOptions(clock: $clock), $revocation);
        $tokenA = $manager->issue(['jti' => 'shared', 'iss' => 'https://a.example', 'aud' => 'api-a', 'exp' => $now + 100]);
        $tokenB = $manager->issue(['jti' => 'shared', 'iss' => 'https://b.example', 'aud' => 'api-b', 'exp' => $now + 100]);

        $revocation->revoke($manager->validate($tokenA));

        self::assertSame('shared', $manager->validate($tokenB)->getId());

        for ($index = 0; $index < 200; $index++) {
            $token = $manager->issue(['jti' => 'bulk-' . $index, 'exp' => $now + 10 + $index]);
            $revocation->revoke($manager->validate($token), 5);
        }

        $now += 5;
        self::assertSame(1, $revocation->count());
        self::assertFalse($revocation->isRevoked($manager->validate($tokenB)));
    }

    #[Test]
    public function purgeRemovesOnlyExpiredEntries(): void
    {
        $now = 1_700_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $revocation = new InMemoryJwtRevocation($clock);
        $manager = new JwtManager(new HmacKey(self::SECRET), new JwtOptions(clock: $clock), $revocation);

        $tokenA = $manager->issue(['jti' => 'a', 'exp' => $now + 10]);
        $tokenB = $manager->issue(['jti' => 'b', 'exp' => $now + 100]);
        $jwtB = $manager->validate($tokenB);
        $revocation->revoke($manager->validate($tokenA));
        $revocation->revoke($jwtB);

        self::assertSame(2, $revocation->count());
        $now += 10;
        $revocation->purge();
        self::assertSame(1, $revocation->count());
        self::assertTrue($revocation->isRevoked($jwtB));
    }
}
