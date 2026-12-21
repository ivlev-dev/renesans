<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Jwt\Exception\ExpiredTokenException;
use Renesans\Jwt\Exception\InvalidClaimException;
use Renesans\Jwt\Exception\SignatureException;
use Renesans\Jwt\JwtValidationOptions;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitRule;
use Renesans\Testing\JwtTestHelper;
use Renesans\Testing\TestClock;

final class JwtAndRateLimitTest extends TestCase
{
    #[Test]
    public function jwtHelperIssuesAndValidatesTokensWithFixedClock(): void
    {
        $clock = new TestClock(1000);
        $secret = 'secret-a-0123456789abcdef0123456789abcdef';
        $helper = new JwtTestHelper($clock, $secret);

        self::assertSame($clock, $helper->clock());
        self::assertSame($secret, $helper->secret());

        $token = $helper->token('u-1', ['role' => 'admin'], 60);
        $jwt = $helper->decode($token);
        self::assertSame('u-1', $jwt->getSubject());
        self::assertSame('admin', $jwt->getClaim('role'));
        self::assertSame(1000 + 60, $jwt->getExpiration());
        self::assertSame(1000, $jwt->getIssuedAt());
        self::assertSame('HS256', $jwt->getAlgorithm()?->value);

        $clock->advance(59);
        self::assertSame('u-1', $helper->decode($token)->getSubject());

        $clock->advance(2);
        try {
            $helper->decode($token);
            self::fail('Expected ExpiredTokenException');
        } catch (ExpiredTokenException) {
            self::addToAssertionCount(1);
        }

        $expired = $helper->expiredToken('u-2', [], 10);
        try {
            $helper->decode($expired);
            self::fail('Expected ExpiredTokenException');
        } catch (ExpiredTokenException) {
            self::addToAssertionCount(1);
        }

        $issued = $helper->issue(['role' => 'editor'], 'u-3', 30);
        $issuedJwt = $helper->decode($issued);
        self::assertSame('u-3', $issuedJwt->getSubject());
        self::assertSame('editor', $issuedJwt->getClaim('role'));
        self::assertSame($clock->now() + 30, $issuedJwt->getExpiration());

        $claims = $helper->issue(['custom' => 'value'], null, 60);
        self::assertSame('value', $helper->decode($claims)->getClaim('custom'));

        $withoutExpiration = $helper->issue(['custom' => 'no-exp']);
        try {
            $helper->decode($withoutExpiration);
            self::fail('Expected InvalidClaimException for missing exp');
        } catch (InvalidClaimException) {
            self::addToAssertionCount(1);
        }
        self::assertSame(
            'no-exp',
            $helper->decode($withoutExpiration, new JwtValidationOptions(requireExpiration: false))->getClaim('custom'),
        );
    }

    #[Test]
    public function jwtHelperDefaultSecretMeetsMinimumLengthAndRequiresExpiration(): void
    {
        $clock = new TestClock(1000);
        $helper = new JwtTestHelper($clock);

        self::assertGreaterThanOrEqual(32, strlen($helper->secret()));

        $token = $helper->token('u-1');
        self::assertSame('u-1', $helper->decode($token)->getSubject());

        $withoutExpiration = $helper->issue(['sub' => 'u-2']);
        try {
            $helper->decode($withoutExpiration);
            self::fail('Expected InvalidClaimException for missing exp');
        } catch (InvalidClaimException) {
            self::addToAssertionCount(1);
        }
        self::assertSame(
            'u-2',
            $helper->decode($withoutExpiration, new JwtValidationOptions(requireExpiration: false))->getSubject(),
        );
    }

    #[Test]
    public function jwtHelperSupportsCustomOptionsAndRejectsForeignSignatures(): void
    {
        $clock = new TestClock(5000);
        $firstSecret = 'first-secret-0123456789abcdef0123456789abcdef';
        $secondSecret = 'second-secret-0123456789abcdef0123456789abcdef';
        $otherSecret = 'other-secret-0123456789abcdef0123456789abcdef';
        $helper = new JwtTestHelper($clock, $firstSecret);
        $token = $helper->token('u-1');

        $managerWithOptions = $helper->manager(\Renesans\Jwt\JwtOptions::withClock(
            $clock->toClosure(),
            issuer: 'https://issuer.test',
            audience: 'api',
        ), $secondSecret);
        $signed = $managerWithOptions->issue([
            'sub' => 'u-2',
            'iss' => 'https://issuer.test',
            'aud' => 'api',
            'exp' => $clock->now() + 60,
        ]);

        try {
            $helper->manager()->validate($signed);
            self::fail('Expected SignatureException');
        } catch (SignatureException) {
            self::addToAssertionCount(1);
        }

        $validated = $helper->manager(\Renesans\Jwt\JwtOptions::withClock(
            $clock->toClosure(),
            issuer: 'https://issuer.test',
            audience: 'api',
        ), $secondSecret)->validate($signed);
        self::assertSame('u-2', $validated->getSubject());
        self::assertSame('u-1', $helper->decode($token)->getSubject());
        self::assertSame($firstSecret, $helper->key()->secret());
        self::assertSame($otherSecret, $helper->key($otherSecret)->secret());
    }

    #[Test]
    public function clockIntegratesWithRateLimitStore(): void
    {
        $clock = new TestClock(1000);
        $store = new InMemoryRateLimitStore($clock->toClosure());
        $rule = new RateLimitRule('login', 2, 60, RateLimitAlgorithm::FixedWindow);

        $first = $store->attempt($rule, 'user-1');
        self::assertTrue($first->allowed);
        self::assertSame(1, $first->remaining);

        $second = $store->attempt($rule, 'user-1');
        self::assertTrue($second->allowed);
        self::assertSame(0, $second->remaining);

        $blocked = $store->attempt($rule, 'user-1');
        self::assertFalse($blocked->allowed);
        self::assertGreaterThan(0, $blocked->retryAfter);

        $clock->advance(60);

        $afterWindow = $store->attempt($rule, 'user-1');
        self::assertTrue($afterWindow->allowed);
        self::assertSame(1, $afterWindow->remaining);
    }
}
