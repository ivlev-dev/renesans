<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\AuthenticationException;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\JwtGuard;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Exception\InvalidClaimException;

final class JwtGuardTest extends TestCase
{
    use AuthTestSupport;

    /**
     * @param string|list<string> $authorization
     */
    private function requestWithAuthorization(string|array $authorization): ServerRequest
    {
        return new ServerRequest('GET', 'https://example.com/', ['Authorization' => $authorization]);
    }

    #[Test]
    public function issuesTokenWithStandardClaims(): void
    {
        $now = 1000;
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $guard = new JwtGuard($provider, $this->jwtManager($this->clock($now)), clock: $this->clock($now));

        $token = $guard->issueToken($user, 3600, ['role' => 'admin', 'sub' => 'override', 'iat' => 1, 'exp' => 1]);

        $jwt = $this->jwtManager($this->clock($now))->validate($token);
        self::assertSame('u-1', $jwt->getClaim('sub'));
        self::assertSame(1000, $jwt->getClaim('iat'));
        self::assertSame(4600, $jwt->getClaim('exp'));
        self::assertSame('admin', $jwt->getClaim('role'));
        $jti = $jwt->getClaim('jti');
        self::assertIsString($jti);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $jti);
    }

    #[Test]
    public function issueTokenSupportsCustomJtiAndZeroTtl(): void
    {
        $now = 2000;
        $guard = new JwtGuard(new InMemoryUserProvider(), $this->jwtManager($this->clock($now)), clock: $this->clock($now));
        $user = new GenericUser('u-1');

        $guardClock = $this->clock($now);
        $withoutExpiration = $this->jwtManager($guardClock, requireExpiration: false);

        $token = $guard->issueToken($user, 0, ['jti' => 'custom-jti']);
        $jwt = $withoutExpiration->validate($token);

        self::assertSame('custom-jti', $jwt->getClaim('jti'));
        self::assertNull($jwt->getClaim('exp'));
        self::assertSame(2000, $jwt->getClaim('iat'));

        $tokenNull = $guard->issueToken($user, null);
        self::assertNull($withoutExpiration->validate($tokenNull)->getClaim('exp'));

        $defaultValidator = $this->jwtManager($guardClock);
        foreach ([$token, $tokenNull] as $tokenWithoutExp) {
            try {
                $defaultValidator->validate($tokenWithoutExp);
                self::fail('Expected InvalidClaimException for token without exp');
            } catch (InvalidClaimException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function issueTokenRejectsNegativeTtl(): void
    {
        $guard = new JwtGuard(new InMemoryUserProvider(), $this->jwtManager());

        $this->expectException(InvalidArgumentException::class);
        $guard->issueToken(new GenericUser('u-1'), -1);
    }

    #[Test]
    public function authenticatesValidBearerToken(): void
    {
        $now = 1000;
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $provider->add($user);
        $jwt = $this->jwtManager($this->clock($now));
        $guard = new JwtGuard($provider, $jwt, clock: $this->clock($now));
        $token = $guard->issueToken($user);

        foreach (["Bearer $token", "bearer $token", "  bEaReR   $token  "] as $header) {
            self::assertSame($user, $guard->authenticate($this->requestWithAuthorization($header)));
        }

        $multi = new ServerRequest('GET', 'https://example.com/', [
            'Authorization' => ['Basic abc', "Bearer $token"],
        ]);
        self::assertSame($user, $guard->authenticate($multi));
    }

    #[Test]
    public function parsesBearerTokenHeader(): void
    {
        self::assertSame('abc.def.ghi', JwtGuard::bearerToken($this->requestWithAuthorization('Bearer abc.def.ghi')));
        self::assertSame('abc', JwtGuard::bearerToken($this->requestWithAuthorization("  bearer\tabc  ")));
        self::assertNull(JwtGuard::bearerToken($this->requestWithAuthorization('Basic abc')));
        self::assertNull(JwtGuard::bearerToken($this->requestWithAuthorization('Bearer ')));
        self::assertNull(JwtGuard::bearerToken($this->requestWithAuthorization('Bearer')));
        self::assertNull(JwtGuard::bearerToken($this->requestWithAuthorization('')));
        self::assertNull(JwtGuard::bearerToken(new ServerRequest('GET', 'https://example.com/')));
        self::assertTrue(JwtGuard::hasBearer($this->requestWithAuthorization('Bearer abc')));
        self::assertFalse(JwtGuard::hasBearer($this->requestWithAuthorization('Basic abc')));
    }

    #[Test]
    public function parsesBearerFastPathAndFallbacks(): void
    {
        self::assertSame('token', JwtGuard::bearerToken($this->requestWithAuthorization('Bearer token   ')));
        self::assertSame('token', JwtGuard::bearerToken($this->requestWithAuthorization("Bearer\t token")));
        self::assertNull(JwtGuard::bearerToken($this->requestWithAuthorization('Bearer token extra')));
        self::assertNull(JwtGuard::bearerToken($this->requestWithAuthorization("Bearer \t")));
        self::assertNull(JwtGuard::bearerToken($this->requestWithAuthorization(['Basic x', 'Bearer '])));
        self::assertSame('second', JwtGuard::bearerToken($this->requestWithAuthorization(['Basic x', 'Bearer second '])));
    }

    #[Test]
    public function returnsNullForInvalidMalformedAndExpiredTokens(): void
    {
        $now = 1000;
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $provider->add($user);
        $clock = $this->clock($now);
        $jwt = $this->jwtManager($clock);
        $guard = new JwtGuard($provider, $jwt, clock: $clock);
        $token = $guard->issueToken($user, 100);

        self::assertNull($guard->authenticate($this->requestWithAuthorization('Bearer not-a-token')));
        self::assertNull($guard->authenticate($this->requestWithAuthorization('Bearer a.b.c')));
        self::assertNull($guard->authenticate(new ServerRequest('GET', 'https://example.com/')));
        self::assertNull($guard->authenticate($this->requestWithAuthorization('Basic ' . $token)));

        $now = 1100;

        self::assertNull($guard->authenticate($this->requestWithAuthorization("Bearer $token")));
    }

    #[Test]
    public function returnsNullForUnknownUserAndCustomPrincipalClaim(): void
    {
        $now = 1000;
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $provider->add($user);
        $jwt = $this->jwtManager($this->clock($now));

        $guard = new JwtGuard($provider, $jwt, clock: $this->clock($now));
        $token = $guard->issueToken(new GenericUser('ghost'));

        self::assertNull($guard->authenticate($this->requestWithAuthorization("Bearer $token")));

        $customGuard = new JwtGuard($provider, $jwt, 'uid', $this->clock($now));
        $customToken = $customGuard->issueToken($user, 3600, ['uid' => 'u-1']);
        self::assertSame($user, $customGuard->authenticate($this->requestWithAuthorization("Bearer $customToken")));

        $missingClaimToken = $customGuard->issueToken($user);
        self::assertNull($customGuard->authenticate($this->requestWithAuthorization("Bearer $missingClaimToken")));
    }

    #[Test]
    public function rejectsNonStringPrincipal(): void
    {
        $now = 1000;
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('1'));
        $jwt = $this->jwtManager($this->clock($now));
        $guard = new JwtGuard($provider, $jwt, 'uid', $this->clock($now));
        $token = $jwt->issue(['uid' => ['x']]);

        self::assertNull($guard->authenticate($this->requestWithAuthorization("Bearer $token")));
    }

    #[Test]
    public function loginAndLogoutAreNotSupported(): void
    {
        $guard = new JwtGuard(new InMemoryUserProvider(), $this->jwtManager());

        try {
            $guard->login(new ServerRequest('GET', 'https://example.com/'), new GenericUser('u-1'));
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException) {
            self::addToAssertionCount(1);
        }

        try {
            $guard->logout(new ServerRequest('GET', 'https://example.com/'));
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException) {
            self::addToAssertionCount(1);
        }
    }
}
