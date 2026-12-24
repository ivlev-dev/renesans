<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\HmacKey;
use Renesans\OAuth2\Server\AccessTokenContext;
use Renesans\OAuth2\Server\Middleware\BearerTokenMiddleware;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;
use Renesans\OAuth2\Server\Tests\Support\RecordingHandler;

final class JwtAccessTokenTest extends OAuthTestCase
{
    private function jwtOptions(?string $secret = 'jwt-access-token-secret-0123456789abcdef'): ServerOptions
    {
        $manager = new JwtManager(
            new HmacKey($secret ?? 'jwt-access-token-secret-0123456789abcdef'),
            new JwtOptions(clock: $this->clock(), issuer: 'https://auth.example.com'),
        );

        return new ServerOptions(
            issuer: 'https://auth.example.com',
            clock: $this->clock(),
            jwtManager: $manager,
            jwtAlgorithm: 'HS256',
            accessTokenTtl: 300,
            introspectionClients: ['web-app', 'service'],
        );
    }

    #[Test]
    public function tokenEndpointIssuesSignedJwtAccessToken(): void
    {
        $options = $this->jwtOptions();
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();

        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $accessToken = (string) $tokens['access_token'];

        self::assertSame(3, count(explode('.', $accessToken)));
        self::assertSame(300, $tokens['expires_in']);
        self::assertSame('openid profile', $tokens['scope']);
        self::assertIsString($tokens['refresh_token']);

        $manager = $options->jwtManager;
        self::assertNotNull($manager);
        $jwt = $manager->validate($accessToken);
        self::assertSame('user-1', $jwt->getSubject());
        self::assertSame('web-app', $jwt->getClaim('client_id'));
        self::assertSame('openid profile', $jwt->getClaim('scope'));
        self::assertSame('https://auth.example.com', $jwt->getIssuer());
        self::assertSame($this->now + 300, $jwt->getExpiration());
        self::assertSame($this->now, $jwt->getIssuedAt());
        self::assertIsString($jwt->getId());
        self::assertNotSame('', $jwt->getId());

        $stored = $accessTokens->findByToken($accessToken);
        self::assertNotNull($stored);
        self::assertSame(TokenGenerator::hash($accessToken), $stored->tokenHash);
        self::assertSame($jwt->getId(), $stored->jti);
        self::assertSame(1, $accessTokens->count());

        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $options);
        $response = $introspection->handle($this->tokenRequest([
            'token' => $accessToken,
        ], 'web-app', 'app-secret'));
        $body = $this->decodeJson($response);
        self::assertTrue($body['active']);
        self::assertSame($jwt->getId(), $body['jti']);
        self::assertSame('Bearer', $body['token_type']);
        self::assertSame('user-1', $body['sub']);
        self::assertSame('https://auth.example.com', $body['iss']);
    }

    #[Test]
    public function middlewareAcceptsJwtAndRejectsTamperedOrForeignSignedTokens(): void
    {
        $options = $this->jwtOptions();
        [$server, $clients, $codes, $accessTokens, , ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $accessToken = (string) $tokens['access_token'];
        $middleware = new BearerTokenMiddleware($accessTokens, $options, ['openid']);

        $handler = new RecordingHandler();
        $response = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $accessToken,
        ]), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($handler->request);
        $context = $handler->request->getAttribute(AccessTokenContext::class);
        self::assertInstanceOf(AccessTokenContext::class, $context);
        self::assertSame('user-1', $context->userId);
        self::assertSame('web-app', $context->clientId);
        self::assertTrue($context->hasScope('openid'));
        self::assertInstanceOf(AccessToken::class, $handler->request->getAttribute('oauth2.token'));

        $tampered = $accessToken;
        $last = $tampered[strlen($tampered) - 1];
        $tampered[strlen($tampered) - 1] = $last === 'A' ? 'B' : 'A';
        $tamperedResponse = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $tampered,
        ]), new RecordingHandler());
        self::assertSame(401, $tamperedResponse->getStatusCode());
        self::assertSame('invalid_token', $this->decodeJson($tamperedResponse)['error']);

        $foreign = new JwtManager(
            new HmacKey('foreign-access-token-secret-0123456789abcdef'),
            new JwtOptions(clock: $this->clock(), issuer: 'https://auth.example.com'),
        );
        $foreignToken = $foreign->issue([
            'sub' => 'user-1',
            'client_id' => 'web-app',
            'scope' => 'openid',
            'jti' => TokenGenerator::generateJti(),
            'iat' => $this->now,
            'nbf' => $this->now,
            'exp' => $this->now + 300,
            'iss' => 'https://auth.example.com',
        ]);
        $accessTokens->save(new AccessToken(
            tokenHash: TokenGenerator::hash($foreignToken),
            clientId: 'web-app',
            userId: 'user-1',
            scopes: ScopeSet::fromString('openid'),
            expiresAt: $this->now + 300,
            createdAt: $this->now,
            jti: 'foreign',
        ));

        $foreignResponse = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $foreignToken,
        ]), new RecordingHandler());
        self::assertSame(401, $foreignResponse->getStatusCode());
        self::assertSame('invalid_token', $this->decodeJson($foreignResponse)['error']);

        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $server->refreshTokens(), $options);
        $foreignIntrospection = $introspection->handle($this->tokenRequest([
            'token' => $foreignToken,
        ], 'web-app', 'app-secret'));
        self::assertSame(['active' => false], $this->decodeJson($foreignIntrospection));
    }

    #[Test]
    public function jwtTokensCanBeRevokedAndExpire(): void
    {
        $options = $this->jwtOptions();
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $accessToken = (string) $tokens['access_token'];
        $middleware = new BearerTokenMiddleware($accessTokens, $options);
        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $options);
        $revocation = $this->revocationEndpoint($clients, $accessTokens, $refreshTokens, $options);

        $revokeResponse = $revocation->handle($this->tokenRequest([
            'token' => $accessToken,
            'token_type_hint' => 'access_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $revokeResponse->getStatusCode());

        $revoked = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $accessToken,
        ]), new RecordingHandler());
        self::assertSame(401, $revoked->getStatusCode());
        self::assertSame('invalid_token', $this->decodeJson($revoked)['error']);

        $inactive = $introspection->handle($this->tokenRequest([
            'token' => $accessToken,
        ], 'web-app', 'app-secret'));
        self::assertSame(['active' => false], $this->decodeJson($inactive));

        $second = $this->issueTokensViaCodeFlow($token, $auth);
        $secondToken = (string) $second['access_token'];
        $this->now += 301;

        $expired = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $secondToken,
        ]), new RecordingHandler());
        self::assertSame(401, $expired->getStatusCode());
        self::assertSame('invalid_token', $this->decodeJson($expired)['error']);

        $expiredIntrospection = $introspection->handle($this->tokenRequest([
            'token' => $secondToken,
        ], 'web-app', 'app-secret'));
        self::assertSame(['active' => false], $this->decodeJson($expiredIntrospection));
    }

    #[Test]
    public function jwtClientCredentialsTokenUsesClientIdAsSubject(): void
    {
        $options = $this->jwtOptions();
        [$server, , , $accessTokens, , ] = $this->createDefaults($options);
        $token = $server->tokenEndpoint();

        $response = $token->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
            'scope' => 'read',
        ], 'service', 'service-secret'));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertIsString($body['access_token']);
        self::assertArrayNotHasKey('refresh_token', $body);

        $manager = $options->jwtManager;
        self::assertNotNull($manager);
        $jwt = $manager->validate((string) $body['access_token']);
        self::assertSame('service', $jwt->getSubject());
        self::assertSame('service', $jwt->getClaim('client_id'));
        self::assertSame('read', $jwt->getClaim('scope'));

        $introspection = $this->introspectionEndpoint(
            $server->clients(),
            $accessTokens,
            $server->refreshTokens(),
            $options,
        );
        $introspected = $this->decodeJson($introspection->handle($this->tokenRequest([
            'token' => (string) $body['access_token'],
        ], 'service', 'service-secret')));
        self::assertTrue($introspected['active']);
        self::assertSame('service', $introspected['client_id']);
        self::assertSame('service', $introspected['sub']);
        self::assertArrayNotHasKey('username', $introspected);
    }
}
