<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\FamilyRevokedException;
use Renesans\OAuth2\Server\Tests\Support\DelayedRefreshTokenStore;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

final class RefreshTokenConcurrencyTest extends OAuthTestCase
{
    private EventLoop $loop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
        parent::tearDown();
    }

    #[Test]
    public function concurrentRefreshRequestsIssueAtMostOneSuccessorAndRevokeFamily(): void
    {
        $options = new ServerOptions(clock: $this->clock());
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $decoratedRefreshTokens = new DelayedRefreshTokenStore($refreshTokens);
        $token = $this->tokenEndpoint($clients, $codes, $accessTokens, $decoratedRefreshTokens, $options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $oldRefresh = (string) $tokens['refresh_token'];

        $responses = $this->runInCoroutine(function () use ($token, $oldRefresh): array {
            $request = fn (): ResponseInterface => $token->handle($this->tokenRequest([
                'grant_type' => 'refresh_token',
                'refresh_token' => $oldRefresh,
            ], 'web-app', 'app-secret'));

            $first = async($request);
            $second = async($request);

            return await(Future::all([$first, $second]));
        });

        self::assertCount(2, $responses);
        $success = null;
        $failure = null;

        foreach ($responses as $response) {
            if ($response->getStatusCode() === 200) {
                $success = $response;

                continue;
            }

            $failure = $response;
        }

        self::assertInstanceOf(ResponseInterface::class, $success);
        self::assertInstanceOf(ResponseInterface::class, $failure);
        self::assertSame(400, $failure->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($failure)['error']);
        $successBody = $this->decodeJson($success);
        $newRefresh = (string) $successBody['refresh_token'];
        $newAccess = (string) $successBody['access_token'];
        self::assertNotSame($oldRefresh, $newRefresh);

        $storedOld = $refreshTokens->findByToken($oldRefresh);
        self::assertNotNull($storedOld);
        self::assertTrue($storedOld->isRevoked());
        $storedNew = $refreshTokens->findByToken($newRefresh);
        self::assertNotNull($storedNew);
        self::assertTrue($storedNew->isRevoked());
        self::assertFalse($storedNew->isUsable($this->now));
        $storedAccess = $accessTokens->findByToken($newAccess);
        self::assertNotNull($storedAccess);
        self::assertTrue($storedAccess->isRevoked());
    }

    #[Test]
    public function concurrentRefreshRevokesFamilyBeforeWinnerSavesDescendants(): void
    {
        $options = new ServerOptions(clock: $this->clock());
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $decoratedRefreshTokens = new DelayedRefreshTokenStore($refreshTokens, delayAfterConsume: true);
        $token = $this->tokenEndpoint($clients, $codes, $accessTokens, $decoratedRefreshTokens, $options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $oldRefresh = (string) $tokens['refresh_token'];

        $responses = $this->runInCoroutine(function () use ($token, $oldRefresh): array {
            $request = fn (): ResponseInterface => $token->handle($this->tokenRequest([
                'grant_type' => 'refresh_token',
                'refresh_token' => $oldRefresh,
            ], 'web-app', 'app-secret'));

            $first = async($request);
            $second = async($request);

            return await(Future::all([$first, $second]));
        });

        self::assertCount(2, $responses);

        foreach ($responses as $response) {
            self::assertSame(400, $response->getStatusCode());
            self::assertSame('invalid_grant', $this->decodeJson($response)['error']);
        }

        $storedOld = $refreshTokens->findByToken($oldRefresh);
        self::assertNotNull($storedOld);
        self::assertTrue($storedOld->isRevoked());
        self::assertSame(1, $refreshTokens->count());
        self::assertSame(1, $accessTokens->count());
        $storedAccess = $accessTokens->findByToken((string) $tokens['access_token']);
        self::assertNotNull($storedAccess);
        self::assertTrue($storedAccess->isRevoked());

        $blocked = false;
        $descendantHash = TokenGenerator::hash('blocked-descendant');

        try {
            $refreshTokens->save(new RefreshToken(
                tokenHash: $descendantHash,
                clientId: 'web-app',
                userId: 'user-1',
                scopes: new ScopeSet(['openid']),
                expiresAt: $this->now + 3600,
                createdAt: $this->now,
                familyId: $storedOld->familyId,
                parentTokenHash: $storedOld->tokenHash,
            ));
        } catch (FamilyRevokedException) {
            $blocked = true;
        }

        self::assertTrue($blocked);
        self::assertNull($refreshTokens->findByHash($descendantHash));
    }

    private function runInCoroutine(callable $callback): mixed
    {
        $future = async($callback);
        $deadline = hrtime(true) + 5_000_000_000;

        while (!$future->isSettled()) {
            if (hrtime(true) >= $deadline) {
                self::fail('Coroutine was not settled in time');
            }

            $this->loop->runOnce(Duration::fromMilliseconds(1));
        }

        return $future->await();
    }
}
