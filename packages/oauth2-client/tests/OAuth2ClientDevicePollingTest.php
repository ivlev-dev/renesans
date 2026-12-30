<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\OAuth2\Client\DeviceAuthorization;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\OAuth2ClientOptions;
use Renesans\OAuth2\Client\Tests\Support\FakeHttpClient;
use Renesans\OAuth2\Client\Tests\Support\OAuth2ClientTestCase;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class OAuth2ClientDevicePollingTest extends OAuth2ClientTestCase
{
    #[Test]
    public function waitForDeviceTokenUsesCoroutineDelayInsideCoroutine(): void
    {
        $loop = new EventLoop();
        Loop::set($loop);
        $timerFired = false;

        try {
            $http = new FakeHttpClient();
            $client = new OAuth2Client(
                new OAuth2ClientOptions(
                    clientId: 'client-id',
                    clientSecret: 'client-secret',
                    redirectUri: 'https://app.example.com/callback',
                    authorizationEndpoint: 'https://idp.example.com/authorize',
                    tokenEndpoint: 'https://idp.example.com/token',
                    scopes: ['read'],
                ),
                $http,
            );
            $authorization = new DeviceAuthorization(
                deviceCode: 'device-code',
                userCode: 'ABCD-EFGH',
                verificationUri: 'https://idp.example.com/verify',
                verificationUriComplete: null,
                expiresIn: 600,
                interval: 1,
                expiresAt: time() + 600,
            );
            $http->enqueue($this->errorResponse(400, 'authorization_pending'));
            $http->enqueue($this->jsonResponse(200, [
                'access_token' => 'device-access',
                'token_type' => 'Bearer',
                'expires_in' => 3600,
            ]));

            $future = async(static fn () => $client->waitForDeviceToken($authorization));
            async(static function () use (&$timerFired): void {
                delay(0.05);
                $timerFired = true;
            });

            $loop->run();
            $token = $future->await();

            self::assertSame('device-access', $token->accessToken);
            self::assertTrue($timerFired);
        } finally {
            Loop::reset();
        }
    }
}
