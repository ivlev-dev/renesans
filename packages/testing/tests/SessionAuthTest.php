<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\GenericUser;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\FileSessionStore;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;
use Renesans\Testing\AuthTestKit;
use Renesans\Testing\SessionTestHelper;
use Renesans\Testing\TestClock;

final class SessionAuthTest extends TestCase
{
    #[Test]
    public function sessionHelperCreatesPersistsAndSignsCookiesForSessions(): void
    {
        $clock = new TestClock(1000);
        $helper = new SessionTestHelper($clock, new SessionOptions(
            cookieLifetime: 3600,
            secure: false,
            gcProbability: 0,
        ));

        self::assertSame($clock, $helper->clock());
        self::assertInstanceOf(InMemorySessionStore::class, $helper->store());

        $session = $helper->createSession(['user_id' => 7], withCsrf: true);
        $stored = $helper->store()->read($session->id());
        self::assertNotNull($stored);
        self::assertSame(7, $stored['data']['user_id']);
        self::assertSame(64, strlen((string) $stored['csrfToken']));
        self::assertSame($stored['csrfToken'], $session->getCsrfToken());

        $cookie = $helper->cookieFor($session);
        self::assertSame('renesans_session', $cookie->name);
        self::assertSame($session->id(), $cookie->value);
        self::assertFalse($cookie->secure);
        self::assertTrue($cookie->httpOnly);
        self::assertSame(3600, $cookie->maxAge);
        self::assertSame(1000 + 3600, $cookie->expiresAt?->getTimestamp());

        $token = $helper->csrfToken($session);
        self::assertSame($session->getCsrfToken(), $token);
        $afterToken = $helper->store()->read($session->id());
        self::assertNotNull($afterToken);
        self::assertSame($token, $afterToken['csrfToken']);

        $session->set('user_id', 8);
        self::assertNull($helper->save($session));
        $updated = $helper->store()->read($session->id());
        self::assertNotNull($updated);
        self::assertSame(8, $updated['data']['user_id']);

        $deleted = $helper->destroy($session);
        self::assertNotNull($deleted);
        self::assertTrue($deleted->isDeleted());
        self::assertNull($helper->store()->read($session->id()));
    }

    #[Test]
    public function sessionHelperExpiresSessionsUsingClock(): void
    {
        $clock = new TestClock(1000);
        $helper = new SessionTestHelper($clock, new SessionOptions(
            idleTimeout: 60,
            absoluteTimeout: 120,
            secure: false,
            gcProbability: 0,
        ));
        $session = $helper->createSession(['value' => 'kept']);
        $request = (new ServerRequest('GET', 'https://example.com/'))
            ->withCookieParams(['renesans_session' => $session->id()]);

        $clock->advance(59);
        $active = $helper->manager()->start($request);
        self::assertSame($session->id(), $active->id());
        self::assertSame('kept', $active->get('value'));
        $helper->manager()->release($active);

        $clock->advance(2);
        $expired = $helper->manager()->start($request);
        self::assertNotSame($session->id(), $expired->id());
        self::assertNull($helper->store()->read($session->id()));
    }

    #[Test]
    public function sessionHelperSupportsFileStoreAndCleansUpTemporaryDirectory(): void
    {
        $directory = sys_get_temp_dir() . '/renesans-testing-sessions-' . bin2hex(random_bytes(6));
        $clock = new TestClock(1000);
        $helper = SessionTestHelper::withFileStore($directory, $clock, new SessionOptions(
            secure: false,
            gcProbability: 0,
        ));

        try {
            self::assertInstanceOf(FileSessionStore::class, $helper->store());
            $session = $helper->createSession(['persisted' => true]);
            $files = glob($directory . '/*.session') ?: [];
            self::assertNotEmpty($files);
            self::assertSame(['persisted' => true], $helper->store()->read($session->id())['data'] ?? null);
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    #[Test]
    public function sessionHelperCookieRoundTripsThroughRequest(): void
    {
        $helper = new SessionTestHelper();
        $session = $helper->createSession(['key' => 'value']);
        $cookie = $helper->cookieFor($session);
        $request = (new ServerRequest('GET', 'http://localhost/'))
            ->withCookieParams([$cookie->name => $cookie->value]);

        $loaded = $helper->manager()->start($request);
        self::assertSame($session->id(), $loaded->id());
        self::assertSame('value', $loaded->get('key'));
    }

    #[Test]
    public function sessionHelperCreatesSessionAndMatchingCookieTogether(): void
    {
        $clock = new TestClock(1000);
        $helper = new SessionTestHelper($clock, new SessionOptions(
            cookieLifetime: 3600,
            secure: false,
            gcProbability: 0,
        ));

        [$session, $cookie] = $helper->createSessionWithCookie(['user_id' => 42], true, 'fixed-session-id');

        self::assertSame('fixed-session-id', $session->id());
        self::assertSame(42, $session->get('user_id'));
        self::assertSame(64, strlen($session->getCsrfToken()));
        self::assertSame('fixed-session-id', $cookie->value);
        self::assertSame(1000 + 3600, $cookie->expiresAt?->getTimestamp());
        self::assertSame($cookie->value, $helper->cookieFor($session)->value);
        self::assertNotNull($helper->store()->read('fixed-session-id'));
    }

    #[Test]
    public function authKitCreatesUsersWithLowCostHashesAndValidatesCredentials(): void
    {
        $clock = new TestClock(2000);
        $kit = new AuthTestKit($clock);
        $user = $kit->createUserForEmail(
            'alice@example.com',
            'u-alice',
            'Secret123',
            ['admin'],
            ['posts.update'],
            ['name' => 'Alice'],
        );

        self::assertSame('alice@example.com', $user->getEmail());
        self::assertSame('Alice', $user->getName());
        self::assertSame(['admin'], $user->getRoles());
        self::assertSame(['posts.update'], $user->getPermissions());
        self::assertNotNull($user->getAuthPassword());
        self::assertNotSame('Secret123', $user->getAuthPassword());
        self::assertSame($user, $kit->provider()->retrieveById('u-alice'));
        self::assertSame($user, $kit->provider()->retrieveByCredentials(['email' => 'alice@example.com']));

        self::assertSame($user, $kit->authenticator()->validate([
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ]));
        self::assertNull($kit->authenticator()->validate([
            'email' => 'alice@example.com',
            'password' => 'wrong',
        ]));
        self::assertNull($kit->authenticator()->validate([
            'email' => 'nobody@example.com',
            'password' => 'Secret123',
        ]));

        $passwordless = $kit->createUser('u-2', null, ['user']);
        self::assertNull($passwordless->getAuthPassword());
        self::assertNull($kit->authenticator()->validate(['email' => 'x@example.com', 'password' => 'anything']));
        self::assertSame($kit->provider(), $kit->provider());
        self::assertSame($clock, $kit->clock());
        self::assertSame($kit->users(), $kit->users());
        self::assertCount(2, $kit->provider()->users());
    }

    #[Test]
    public function authKitAttemptLoginAndRememberQueueCookies(): void
    {
        $kit = new AuthTestKit();
        $user = $kit->createUserForEmail('bob@example.com', 'u-bob', 'Secret123', ['editor']);
        $session = $kit->sessions()->createSession();
        $jar = new \Renesans\Cookie\CookieJar();
        $request = (new ServerRequest('POST', 'http://localhost/login'))
            ->withAttribute(Session::class, $session)
            ->withAttribute(\Renesans\Cookie\CookieJar::class, $jar);

        $authenticated = $kit->manager()->attempt($request, [
            'email' => 'bob@example.com',
            'password' => 'Secret123',
        ], true);

        self::assertSame($user, $authenticated);
        self::assertSame('u-bob', $session->get($kit->sessionGuard()->sessionKey()));
        self::assertTrue($session->isRegenerated());
        self::assertSame(1, $kit->rememberStore()->count());
        self::assertTrue($jar->has('renesans_remember'));

        $badRequest = (new ServerRequest('POST', 'http://localhost/login'))
            ->withAttribute(Session::class, $kit->sessions()->createSession());
        self::assertNull($kit->manager()->attempt($badRequest, [
            'email' => 'bob@example.com',
            'password' => 'bad',
        ]));
    }

    #[Test]
    public function authKitLoginSessionPersistsAuthenticatedUserId(): void
    {
        $kit = new AuthTestKit();
        $user = $kit->createUser('u-1', 'password');
        $session = $kit->sessions()->createSession(['foo' => 'bar']);

        $kit->loginSession($session, $user);

        $stored = $kit->sessions()->store()->read($session->id());
        self::assertNotNull($stored);
        self::assertSame('u-1', $stored['data']['auth.user_id']);
        self::assertSame('bar', $stored['data']['foo']);
        self::assertSame($user, $kit->sessionGuard()->authenticate(
            (new ServerRequest('GET', 'http://localhost/'))->withAttribute(Session::class, $session),
        ));
    }

    #[Test]
    public function testUserFactoryExposesConvenienceMethods(): void
    {
        $plain = \Renesans\Testing\TestUser::withoutPassword('u-1', ['user'], [], ['name' => 'Plain']);
        self::assertNull($plain->getAuthPassword());
        self::assertSame('Plain', $plain->getName());

        $hashed = \Renesans\Testing\TestUser::withHash('u-2', '$2y$04$hash', ['admin'], ['*']);
        self::assertSame('$2y$04$hash', $hashed->getAuthPassword());
        self::assertSame(['admin'], $hashed->getRoles());
        self::assertSame(['*'], $hashed->getPermissions());

        $factory = \Renesans\Testing\TestUser::factory();
        $created = $factory->createForEmail('dave@example.com', 'u-dave', 'Pass123');
        self::assertInstanceOf(GenericUser::class, $created);
        self::assertTrue($factory->hasher()->verify('Pass123', (string) $created->getAuthPassword()));
        self::assertSame('u-dave', $created->getAuthIdentifier());
    }
}
