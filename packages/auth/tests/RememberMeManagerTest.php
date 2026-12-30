<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\RememberToken;
use Renesans\Auth\RememberTokenConsumeResult;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Cookie\SameSite;
use Renesans\Http\Message\ServerRequest;

final class RememberMeManagerTest extends TestCase
{
    use AuthTestSupport;

    private function requestWithCookie(string $name, ?string $value): ServerRequest
    {
        $request = new ServerRequest('GET', 'https://example.com/');

        return $value === null ? $request : $request->withCookieParams([$name => $value]);
    }

    private function base64Url32(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    #[Test]
    public function defaultOptionsAreSecure(): void
    {
        $options = RememberMeOptions::default();

        self::assertSame('renesans_remember', $options->cookieName);
        self::assertSame(2592000, $options->lifetime);
        self::assertTrue($options->secure);
        self::assertTrue($options->httpOnly);
        self::assertSame(SameSite::Lax, $options->sameSite);
        self::assertSame('/', $options->path);
        self::assertNull($options->domain);
        self::assertFalse($options->partitioned);
        self::assertSame(16, $options->selectorBytes);
        self::assertSame(32, $options->validatorBytes);
    }

    #[Test]
    public function optionsRejectInvalidValues(): void
    {
        $cases = [
            static fn (): RememberMeOptions => new RememberMeOptions(cookieName: 'bad name'),
            static fn (): RememberMeOptions => new RememberMeOptions(cookieName: ''),
            static fn (): RememberMeOptions => new RememberMeOptions(lifetime: 0),
            static fn (): RememberMeOptions => new RememberMeOptions(lifetime: -5),
            static fn (): RememberMeOptions => new RememberMeOptions(secure: false, sameSite: SameSite::None),
            static fn (): RememberMeOptions => new RememberMeOptions(path: 'no-slash'),
            static fn (): RememberMeOptions => new RememberMeOptions(path: '/a;b'),
            static fn (): RememberMeOptions => new RememberMeOptions(domain: 'bad domain'),
            static fn (): RememberMeOptions => new RememberMeOptions(selectorBytes: 4),
            static fn (): RememberMeOptions => new RememberMeOptions(selectorBytes: 65),
            static fn (): RememberMeOptions => new RememberMeOptions(validatorBytes: 8),
            static fn (): RememberMeOptions => new RememberMeOptions(validatorBytes: 65),
            static fn (): RememberMeOptions => new RememberMeOptions(cookieName: '__Host-x', secure: false),
            static fn (): RememberMeOptions => new RememberMeOptions(cookieName: '__Host-x', domain: 'example.com'),
            static fn (): RememberMeOptions => new RememberMeOptions(cookieName: '__Secure-x', secure: false),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function loginCreatesCookieAndHashedToken(): void
    {
        $now = 1000;
        $store = new InMemoryRememberTokenStore();
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $provider->add($user);
        $options = new RememberMeOptions(lifetime: 3600, domain: 'example.com');
        $manager = new RememberMeManager($store, $provider, $options, $this->clock($now));

        $cookie = $manager->login(new ServerRequest('GET', 'https://example.com/'), $user);

        self::assertSame('renesans_remember', $cookie->name);
        self::assertSame(1, $store->count());
        self::assertSame(1, substr_count($cookie->value, ':'));
        [$selector, $validator] = explode(':', $cookie->value);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $selector);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $validator);
        self::assertSame('3600', (string) $cookie->maxAge);
        self::assertSame(4600, $cookie->expiresAt?->getTimestamp());
        self::assertTrue($cookie->secure);
        self::assertTrue($cookie->httpOnly);
        self::assertSame('Lax', $cookie->sameSite->value);
        self::assertSame('/', $cookie->path);
        self::assertSame('example.com', $cookie->domain);
        self::assertFalse($cookie->partitioned);

        $token = $store->find($selector);
        self::assertNotNull($token);
        self::assertSame('u-1', $token->getUserId());
        self::assertSame(4600, $token->getExpiresAt());
        self::assertSame(hash('sha256', $validator), $token->getValidatorHash());
        self::assertNotSame($validator, $token->getValidatorHash());
    }

    #[Test]
    public function authenticateValidTokenRotatesTokenAndCookie(): void
    {
        $now = 1000;
        $store = new InMemoryRememberTokenStore();
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $provider->add($user);
        $manager = new RememberMeManager($store, $provider, new RememberMeOptions(lifetime: 3600), $this->clock($now));
        $cookie = $manager->login(new ServerRequest('GET', 'https://example.com/'), $user);
        [$oldSelector] = explode(':', $cookie->value);

        $result = $manager->authenticate($this->requestWithCookie('renesans_remember', $cookie->value));

        self::assertSame($user, $result->user);
        self::assertTrue($result->viaRemember);
        self::assertTrue($result->isAuthenticated());
        self::assertNull($result->forgetCookie);
        self::assertNotNull($result->cookie);
        self::assertNotSame($cookie->value, $result->cookie->value);
        self::assertNull($store->find($oldSelector));
        self::assertSame(1, $store->count());
        [$newSelector] = explode(':', $result->cookie->value);
        $found = $store->find($newSelector);
        self::assertNotNull($found);
        self::assertSame('u-1', $found->getUserId());
    }

    #[Test]
    public function authenticateWithoutCookieReturnsEmptyResult(): void
    {
        $now = 1000;
        $manager = new RememberMeManager(
            new InMemoryRememberTokenStore(),
            new InMemoryUserProvider(),
            new RememberMeOptions(),
            $this->clock($now),
        );

        $result = $manager->authenticate(new ServerRequest('GET', 'https://example.com/'));

        self::assertNull($result->user);
        self::assertNull($result->cookie);
        self::assertNull($result->forgetCookie);
        self::assertFalse($result->viaRemember);
        self::assertFalse($result->isAuthenticated());
    }

    #[Test]
    public function authenticateExpiredTokenDeletesItAndForgetsCookie(): void
    {
        $now = 1000;
        $store = new InMemoryRememberTokenStore();
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $provider->add($user);
        $options = new RememberMeOptions(lifetime: 3600, domain: 'example.com');
        $manager = new RememberMeManager($store, $provider, $options, $this->clock($now));
        $cookie = $manager->login(new ServerRequest('GET', 'https://example.com/'), $user);
        [$selector] = explode(':', $cookie->value);

        $now = 4600;
        $result = $manager->authenticate($this->requestWithCookie('renesans_remember', $cookie->value));

        self::assertNull($result->user);
        self::assertNull($result->cookie);
        self::assertFalse($result->viaRemember);
        self::assertNotNull($result->forgetCookie);
        self::assertSame('renesans_remember', $result->forgetCookie->name);
        self::assertSame('', $result->forgetCookie->value);
        self::assertSame(0, $result->forgetCookie->maxAge);
        self::assertSame('example.com', $result->forgetCookie->domain);
        self::assertTrue($result->forgetCookie->secure);
        self::assertTrue($result->forgetCookie->isDeleted());
        self::assertNull($store->find($selector));
    }

    #[Test]
    public function authenticateRejectsValidatorMismatch(): void
    {
        $now = 1000;
        $store = new InMemoryRememberTokenStore();
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $provider->add($user);
        $manager = new RememberMeManager($store, $provider, new RememberMeOptions(lifetime: 3600), $this->clock($now));
        $cookie = $manager->login(new ServerRequest('GET', 'https://example.com/'), $user);
        [$selector] = explode(':', $cookie->value);
        $forged = $selector . ':' . $this->base64Url32();

        $result = $manager->authenticate($this->requestWithCookie('renesans_remember', $forged));

        self::assertNull($result->user);
        self::assertNull($result->cookie);
        self::assertFalse($result->viaRemember);
        self::assertNotNull($result->forgetCookie);
        self::assertNotNull($store->find($selector));
    }

    #[Test]
    public function consumeIsAtomicAndDetectsReuse(): void
    {
        $store = new InMemoryRememberTokenStore();
        $token = new RememberToken('s1', 'u-1', hash('sha256', 'v1'), 2000);
        $store->save($token);

        self::assertFalse($store->consume('s1', hash('sha256', 'wrong'), 1000)->isConsumed());
        self::assertNotNull($store->find('s1'));

        $first = $store->consume('s1', hash('sha256', 'v1'), 1000);
        self::assertTrue($first->isConsumed());
        self::assertNotNull($first->token);
        self::assertSame('u-1', $first->token->getUserId());
        self::assertNull($store->find('s1'));

        self::assertFalse($store->consume('s1', hash('sha256', 'wrong'), 1001)->isReuse());
        $second = $store->consume('s1', hash('sha256', 'v1'), 1001);
        self::assertFalse($second->isConsumed());
        self::assertTrue($second->isReuse());
        self::assertSame('u-1', $second->reusedUserId);
        self::assertSame(RememberTokenConsumeResult::STATUS_REUSE, $second->status);

        $store->save(new RememberToken('s2', 'u-1', hash('sha256', 'v2'), 2000));
        $store->gc(2000);
        self::assertFalse($store->consume('s1', hash('sha256', 'v1'), 2000)->isReuse());
        self::assertFalse($store->consume('s2', hash('sha256', 'v2'), 2000)->isConsumed());
        self::assertNull($store->find('s2'));
    }

    #[Test]
    public function replayingRotatedCookieInvalidatesNewTokenChain(): void
    {
        $now = 1000;
        $store = new InMemoryRememberTokenStore();
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $provider->add($user);
        $manager = new RememberMeManager($store, $provider, new RememberMeOptions(lifetime: 3600), $this->clock($now));
        $firstCookie = $manager->login(new ServerRequest('GET', 'https://example.com/'), $user);

        $firstAuth = $manager->authenticate($this->requestWithCookie('renesans_remember', $firstCookie->value));
        self::assertTrue($firstAuth->isAuthenticated());
        self::assertNotNull($firstAuth->cookie);
        [$newSelector] = explode(':', $firstAuth->cookie->value);
        self::assertNotNull($store->find($newSelector));

        [$oldSelector] = explode(':', $firstCookie->value);
        $forgedReplay = $manager->authenticate($this->requestWithCookie(
            'renesans_remember',
            $oldSelector . ':' . $this->base64Url32(),
        ));
        self::assertFalse($forgedReplay->isAuthenticated());
        self::assertNotNull($store->find($newSelector));

        $replay = $manager->authenticate($this->requestWithCookie('renesans_remember', $firstCookie->value));
        self::assertFalse($replay->isAuthenticated());
        self::assertFalse($replay->viaRemember);
        self::assertNotNull($replay->forgetCookie);
        self::assertNull($store->find($newSelector));
        self::assertSame(0, $store->count());
    }

    #[Test]
    public function authenticateRejectsMalformedAndUnknownTokens(): void
    {
        $now = 1000;
        $store = new InMemoryRememberTokenStore();
        $provider = new InMemoryUserProvider();
        $manager = new RememberMeManager($store, $provider, new RememberMeOptions(lifetime: 3600), $this->clock($now));

        $invalidValues = [
            'garbage',
            'a:b',
            '!!!:' . $this->base64Url32(),
            str_repeat('A', 22) . ':' . $this->base64Url32(),
        ];

        foreach ($invalidValues as $value) {
            $result = $manager->authenticate($this->requestWithCookie('renesans_remember', $value));
            self::assertNull($result->user);
            self::assertNotNull($result->forgetCookie);
            self::assertFalse($result->viaRemember);
        }
    }

    #[Test]
    public function authenticateUnknownUserDeletesTokenAndForgetsCookie(): void
    {
        $now = 1000;
        $store = new InMemoryRememberTokenStore();
        $provider = new InMemoryUserProvider();
        $manager = new RememberMeManager($store, $provider, new RememberMeOptions(lifetime: 3600), $this->clock($now));
        $cookie = $manager->login(new ServerRequest('GET', 'https://example.com/'), new GenericUser('ghost'));
        [$selector] = explode(':', $cookie->value);

        $result = $manager->authenticate($this->requestWithCookie('renesans_remember', $cookie->value));

        self::assertNull($result->user);
        self::assertNotNull($result->forgetCookie);
        self::assertNull($store->find($selector));
    }

    #[Test]
    public function logoutDeletesTokenAndForgetsCookie(): void
    {
        $now = 1000;
        $store = new InMemoryRememberTokenStore();
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $provider->add($user);
        $manager = new RememberMeManager($store, $provider, new RememberMeOptions(lifetime: 3600), $this->clock($now));
        $cookie = $manager->login(new ServerRequest('GET', 'https://example.com/'), $user);
        [$selector] = explode(':', $cookie->value);

        $forget = $manager->logout($this->requestWithCookie('renesans_remember', $cookie->value));

        self::assertNotNull($forget);
        self::assertTrue($forget->isDeleted());
        self::assertSame('renesans_remember', $forget->name);
        self::assertNull($store->find($selector));
        self::assertSame(0, $store->count());
        self::assertNull($manager->logout(new ServerRequest('GET', 'https://example.com/')));
        self::assertNotNull($manager->logout($this->requestWithCookie('renesans_remember', 'broken')));
    }

    #[Test]
    public function clearForUserRemovesOnlyUserTokens(): void
    {
        $store = new InMemoryRememberTokenStore();
        $store->save(new RememberToken('s1', 'u-1', 'h1', 5000));
        $store->save(new RememberToken('s2', 'u-1', 'h2', 5000));
        $store->save(new RememberToken('s3', 'u-2', 'h3', 5000));
        $now = 1000;
        $manager = new RememberMeManager(
            $store,
            new InMemoryUserProvider(),
            new RememberMeOptions(),
            $this->clock($now),
        );

        $manager->clearForUser('u-1');

        self::assertNull($store->find('s1'));
        self::assertNull($store->find('s2'));
        self::assertNotNull($store->find('s3'));
        self::assertSame(1, $store->count());
    }

    #[Test]
    public function storeSupportsFindSaveDeleteAndGc(): void
    {
        $store = new InMemoryRememberTokenStore();
        $expired = new RememberToken('expired', 'u-1', 'h', 1000);
        $valid = new RememberToken('valid', 'u-1', 'h', 2000);
        $store->save($expired);
        $store->save($valid);

        self::assertSame(2, $store->count());
        self::assertSame($expired, $store->find('expired'));
        self::assertTrue($expired->isExpired(1000));
        self::assertFalse($expired->isExpired(999));
        self::assertTrue($valid->isExpired(2001));

        self::assertSame(1, $store->gc(1500));
        self::assertNull($store->find('expired'));
        self::assertNotNull($store->find('valid'));
        self::assertSame(1, $store->count());
        self::assertSame(0, $store->gc(1500));

        $store->delete('valid');
        self::assertNull($store->find('valid'));
        self::assertSame(0, $store->count());
        self::assertCount(0, $store->all());

        $store->save(new RememberToken('a', 'u-1', 'h', 5000));
        $store->save(new RememberToken('b', 'u-2', 'h', 5000));
        $store->deleteForUser('u-1');
        self::assertCount(1, $store->all());
    }

    #[Test]
    public function tokenRejectsInvalidValues(): void
    {
        $cases = [
            static fn (): RememberToken => new RememberToken('', 'u-1', 'h', 100),
            static fn (): RememberToken => new RememberToken('s', '', 'h', 100),
            static fn (): RememberToken => new RememberToken('s', 'u-1', '', 100),
            static fn (): RememberToken => new RememberToken('s', 'u-1', 'h', -1),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
