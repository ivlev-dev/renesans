<?php

declare(strict_types=1);

namespace Renesans\Jwt\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Jwt\Exception\ExpiredTokenException;
use Renesans\Jwt\Exception\InvalidClaimException;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\JwtValidationOptions;
use Renesans\Jwt\Key\HmacKey;

final class ClaimsValidationTest extends TestCase
{
    private const NOW = 1_700_000_000;
    private const EXP = self::NOW + 3600;
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    #[Test]
    public function rejectsInvalidAudienceListEvenWhenExpectedAudienceIsString(): void
    {
        $token = $this->manager()->issue(['sub' => 'u', 'aud' => ['api-a', 123], 'exp' => self::EXP]);
        $expected = $this->manager(self::NOW, new JwtOptions(audience: 'api-a'));

        $this->expectException(InvalidClaimException::class);
        $expected->validate($token);
    }

    #[Test]
    public function rejectsTokenWithoutExpirationByDefault(): void
    {
        $manager = $this->manager();
        $token = $manager->issue(['sub' => 'u']);

        $this->expectException(InvalidClaimException::class);
        $manager->validate($token);
    }

    #[Test]
    public function allowsMissingExpirationOnlyWhenExplicitlyDisabled(): void
    {
        $token = $this->manager()->issue(['sub' => 'u']);

        $allowedByOptions = $this->manager(self::NOW, new JwtOptions(requireExpiration: false));
        self::assertSame('u', $allowedByOptions->validate($token)->getSubject());

        $allowedPerCall = $this->manager()->validate($token, new JwtValidationOptions(requireExpiration: false));
        self::assertSame('u', $allowedPerCall->getSubject());
    }

    #[Test]
    public function validatesExpirationBoundary(): void
    {
        $issuer = $this->manager();
        $token = $issuer->issue(['sub' => 'u', 'exp' => self::NOW + 10]);

        self::assertSame('u', $this->manager(self::NOW + 9)->validate($token)->getSubject());

        $this->expectException(ExpiredTokenException::class);
        $this->manager(self::NOW + 10)->validate($token);
    }

    #[Test]
    public function appliesLeewayToExpiration(): void
    {
        $token = $this->manager()->issue(['sub' => 'u', 'exp' => self::NOW + 10]);
        $leewayManager = $this->manager(self::NOW + 14, new JwtOptions(leeway: 5));

        self::assertSame('u', $leewayManager->validate($token)->getSubject());
        self::assertSame('u', $this->manager(self::NOW + 14)->validate($token, new JwtValidationOptions(leeway: 5))->getSubject());

        try {
            $this->manager(self::NOW + 15, new JwtOptions(leeway: 5))->validate($token);
            self::fail('Expected expired token at leeway boundary');
        } catch (ExpiredTokenException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function rejectsNotBeforeInFuture(): void
    {
        $token = $this->manager()->issue(['sub' => 'u', 'nbf' => self::NOW + 10, 'exp' => self::EXP]);

        $this->expectException(InvalidClaimException::class);
        $this->manager(self::NOW + 9)->validate($token);
    }

    #[Test]
    public function acceptsNotBeforeWithLeewayAndAtBoundary(): void
    {
        $token = $this->manager()->issue(['sub' => 'u', 'nbf' => self::NOW + 10, 'exp' => self::EXP]);

        self::assertSame('u', $this->manager(self::NOW + 10)->validate($token)->getSubject());
        self::assertSame('u', $this->manager(self::NOW + 5, new JwtOptions(leeway: 5))->validate($token)->getSubject());
    }

    #[Test]
    public function rejectsIssuedAtInFuture(): void
    {
        $token = $this->manager()->issue(['sub' => 'u', 'iat' => self::NOW + 10, 'exp' => self::EXP]);

        $this->expectException(InvalidClaimException::class);
        $this->manager(self::NOW + 9)->validate($token);
    }

    #[Test]
    public function acceptsIssuedAtWithLeewayAndAllowsDisablingCheck(): void
    {
        $token = $this->manager()->issue(['sub' => 'u', 'iat' => self::NOW + 10, 'exp' => self::EXP]);

        self::assertSame('u', $this->manager(self::NOW + 5, new JwtOptions(leeway: 5))->validate($token)->getSubject());
        self::assertSame('u', $this->manager(self::NOW)->validate($token, new JwtValidationOptions(validateIat: false))->getSubject());
    }

    #[Test]
    public function rejectsNonIntegerTimeClaims(): void
    {
        foreach (['exp' => 'tomorrow', 'nbf' => 'now', 'iat' => 1.5] as $claim => $value) {
            $claims = ['sub' => 'u', 'exp' => self::EXP, $claim => $value];
            $token = $this->manager()->issue($claims);

            try {
                $this->manager()->validate($token);
                self::fail('Expected invalid claim for ' . $claim);
            } catch (InvalidClaimException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function validatesIssuerAgainstStringAndList(): void
    {
        $token = $this->manager()->issue(['sub' => 'u', 'iss' => 'issuer-a', 'exp' => self::EXP]);

        self::assertSame('u', $this->manager(self::NOW, new JwtOptions(issuer: 'issuer-a'))->validate($token)->getSubject());
        self::assertSame('u', $this->manager(self::NOW, new JwtOptions(issuer: ['issuer-a', 'issuer-b']))->validate($token)->getSubject());
        self::assertSame('u', $this->manager(self::NOW, new JwtOptions(issuer: 'other'))->validate($token, new JwtValidationOptions(issuer: 'issuer-a'))->getSubject());

        $this->expectException(InvalidClaimException::class);
        $this->manager(self::NOW, new JwtOptions(issuer: 'issuer-b'))->validate($token);
    }

    #[Test]
    public function rejectsMissingOrInvalidIssuerWhenExpected(): void
    {
        $manager = $this->manager(self::NOW, new JwtOptions(issuer: 'issuer-a'));

        try {
            $manager->validate($this->manager()->issue(['sub' => 'u', 'exp' => self::EXP]));
            self::fail('Expected missing issuer rejection');
        } catch (InvalidClaimException) {
            self::addToAssertionCount(1);
        }

        try {
            $manager->validate($this->manager()->issue(['sub' => 'u', 'iss' => 123, 'exp' => self::EXP]));
            self::fail('Expected non-string issuer rejection');
        } catch (InvalidClaimException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function validatesAudienceStringAndListIntersection(): void
    {
        $stringToken = $this->manager()->issue(['sub' => 'u', 'aud' => 'api-a', 'exp' => self::EXP]);
        $listToken = $this->manager()->issue(['sub' => 'u', 'aud' => ['api-a', 'api-b'], 'exp' => self::EXP]);

        self::assertSame(['api-a'], $this->manager()->validate($stringToken)->getAudience());
        self::assertSame(['api-a', 'api-b'], $this->manager()->validate($listToken)->getAudience());
        self::assertSame('u', $this->manager(self::NOW, new JwtOptions(audience: 'api-a'))->validate($stringToken)->getSubject());
        self::assertSame('u', $this->manager(self::NOW, new JwtOptions(audience: ['api-c', 'api-b']))->validate($listToken)->getSubject());
        self::assertSame('u', $this->manager(self::NOW, new JwtOptions(audience: 'api-b'))->validate($listToken)->getSubject());
    }

    #[Test]
    public function rejectsInvalidAudience(): void
    {
        $manager = $this->manager(self::NOW, new JwtOptions(audience: 'api-a'));
        $token = $this->manager()->issue(['sub' => 'u', 'aud' => 'api-b', 'exp' => self::EXP]);

        try {
            $manager->validate($token);
            self::fail('Expected audience mismatch');
        } catch (InvalidClaimException) {
            self::addToAssertionCount(1);
        }

        try {
            $manager->validate($this->manager()->issue(['sub' => 'u', 'exp' => self::EXP]));
            self::fail('Expected missing audience');
        } catch (InvalidClaimException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->manager()->validate($this->manager()->issue(['sub' => 'u', 'aud' => 100, 'exp' => self::EXP]));
            self::fail('Expected invalid audience type');
        } catch (InvalidClaimException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->manager()->validate($this->manager()->issue(['sub' => 'u', 'aud' => ['ok', 5], 'exp' => self::EXP]));
            self::fail('Expected invalid audience list item');
        } catch (InvalidClaimException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function validatesSubAndJtiTypes(): void
    {
        foreach (['sub' => 123, 'jti' => ['id']] as $claim => $value) {
            $token = $this->manager()->issue(['sub' => 'u', 'exp' => self::EXP, $claim => $value]);

            try {
                $this->manager()->validate($token);
                self::fail('Expected invalid type for ' . $claim);
            } catch (InvalidClaimException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function validatesRequiredClaims(): void
    {
        $manager = $this->manager(self::NOW, new JwtOptions(requiredClaims: ['sub', 'jti']));
        $complete = $this->manager()->issue(['sub' => 'u', 'jti' => 'id-1', 'exp' => self::EXP]);
        self::assertSame('id-1', $manager->validate($complete)->getId());

        try {
            $manager->validate($this->manager()->issue(['sub' => 'u', 'exp' => self::EXP]));
            self::fail('Expected missing required claim');
        } catch (InvalidClaimException) {
            self::addToAssertionCount(1);
        }

        self::assertSame('u', $this->manager()->validate(
            $this->manager()->issue(['sub' => 'u', 'exp' => self::EXP]),
            new JwtValidationOptions(requiredClaims: ['sub']),
        )->getSubject());
    }

    #[Test]
    public function perCallOptionsOverrideIssuerAndAudience(): void
    {
        $token = $this->manager()->issue(['sub' => 'u', 'iss' => 'iss-b', 'aud' => 'aud-b', 'exp' => self::EXP]);
        $manager = $this->manager(self::NOW, new JwtOptions(issuer: 'iss-a', audience: 'aud-a'));

        $jwt = $manager->validate($token, new JwtValidationOptions(issuer: 'iss-b', audience: 'aud-b'));
        self::assertSame('u', $jwt->getSubject());
    }

    #[Test]
    public function usesClockFromOptionsForIssueAndValidate(): void
    {
        $manager = $this->manager();
        $token = $manager->issue(['sub' => 'u', 'exp' => self::NOW + 1]);
        $jwt = $manager->validate($token);

        self::assertSame(self::NOW, $jwt->getIssuedAt());
    }

    #[Test]
    public function rejectsNegativeLeeway(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JwtOptions(leeway: -1);
    }

    private function manager(int $now = self::NOW, ?JwtOptions $options = null): JwtManager
    {
        $options ??= new JwtOptions(clock: static fn (): int => $now);
        $options = new JwtOptions(
            leeway: $options->leeway,
            issuer: $options->issuer,
            audience: $options->audience,
            requiredClaims: $options->requiredClaims,
            algorithm: $options->algorithm,
            typ: $options->typ,
            clock: static fn (): int => $now,
            requireExpiration: $options->requireExpiration,
        );

        return new JwtManager(new HmacKey(self::SECRET, 'kid-1'), $options);
    }
}
