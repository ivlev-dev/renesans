<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\OAuth2\Server\Security\Pkce;

final class PkceTest extends TestCase
{
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    #[Test]
    public function s256ChallengeMatchesRfc7636Vector(): void
    {
        self::assertSame(self::CHALLENGE, Pkce::challengeFromVerifier(self::VERIFIER, Pkce::METHOD_S256));
        self::assertTrue(Pkce::verify(self::VERIFIER, self::CHALLENGE, Pkce::METHOD_S256));
        self::assertFalse(Pkce::verify(self::VERIFIER . 'x', self::CHALLENGE, Pkce::METHOD_S256));
        self::assertFalse(Pkce::verify('short', self::CHALLENGE, Pkce::METHOD_S256));
        self::assertFalse(Pkce::verify(self::VERIFIER, 'invalid-challenge', Pkce::METHOD_S256));
        self::assertFalse(Pkce::verify(self::VERIFIER, self::CHALLENGE, 'unknown'));
    }

    #[Test]
    public function plainMethodComparesVerifierAndChallenge(): void
    {
        self::assertSame(self::VERIFIER, Pkce::challengeFromVerifier(self::VERIFIER, Pkce::METHOD_PLAIN));
        self::assertTrue(Pkce::verify(self::VERIFIER, self::VERIFIER, Pkce::METHOD_PLAIN));
        self::assertFalse(Pkce::verify(self::VERIFIER, self::VERIFIER . 'x', Pkce::METHOD_PLAIN));
        self::assertTrue(Pkce::isValidMethod('S256'));
        self::assertTrue(Pkce::isValidMethod('plain'));
        self::assertFalse(Pkce::isValidMethod('s256'));
        self::assertTrue(Pkce::isValidChallenge(self::CHALLENGE, 'S256'));
        self::assertFalse(Pkce::isValidChallenge('abc', 'S256'));
        self::assertTrue(Pkce::isValidChallenge(self::VERIFIER, 'plain'));
    }

    #[Test]
    public function rejectsInvalidVerifierAndMethods(): void
    {
        self::assertFalse(Pkce::isValidVerifier('too-short'));
        self::assertFalse(Pkce::isValidVerifier(str_repeat('a', 129)));
        self::assertFalse(Pkce::isValidVerifier(str_repeat('a', 128) . '!'));
        self::assertTrue(Pkce::isValidVerifier(str_repeat('a', 43)));
        self::assertTrue(Pkce::isValidVerifier(str_repeat('a', 128)));

        try {
            Pkce::challengeFromVerifier('invalid');
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            Pkce::challengeFromVerifier(self::VERIFIER, 'MD5');
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }
}
