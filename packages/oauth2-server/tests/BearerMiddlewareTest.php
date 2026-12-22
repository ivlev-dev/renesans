<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\ServerRequest;
use Renesans\OAuth2\Server\AccessTokenContext;
use Renesans\OAuth2\Server\Middleware\BearerTokenMiddleware;
use Renesans\OAuth2\Server\Middleware\ResourceServerMiddleware;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;
use Renesans\OAuth2\Server\Tests\Support\RecordingHandler;

final class BearerMiddlewareTest extends OAuthTestCase
{
    /**
     * @param list<string> $scopes
     * @return array{0: string, 1: ServerOptions, 2: InMemoryAccessTokenStore}
     */
    private function issueToken(array $scopes = ['read'], string $userId = 'user-1'): array
    {
        $options = new ServerOptions(clock: $this->clock());
        [$server, , , $accessTokens, , ] = $this->createDefaults($options);
        $issued = $server->tokenService()->issueAccessToken('web-app', $userId, ScopeSet::fromArray($scopes));

        return [$issued->value, $options, $accessTokens];
    }

    #[Test]
    public function validTokenPassesRequestWithAttributes(): void
    {
        [$rawToken, $options, $accessTokens] = $this->issueToken(['read', 'write']);
        $middleware = new BearerTokenMiddleware($accessTokens, $options, ['read']);
        $handler = new RecordingHandler();
        $request = new ServerRequest('GET', 'https://api.example.com/resource', [
            'Authorization' => 'Bearer ' . $rawToken,
        ]);

        $response = $middleware->process($request, $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ok', (string) $response->getBody());
        self::assertNotNull($handler->request);
        $token = $handler->request->getAttribute(AccessToken::class);
        self::assertInstanceOf(AccessToken::class, $token);
        self::assertSame('web-app', $token->clientId);
        self::assertSame('user-1', $token->userId);
        self::assertSame($token, $handler->request->getAttribute('oauth2.token'));

        $context = $handler->request->getAttribute(AccessTokenContext::class);
        self::assertInstanceOf(AccessTokenContext::class, $context);
        self::assertSame($context, $handler->request->getAttribute('oauth2.context'));
        self::assertSame('user-1', $context->userId);
        self::assertSame('web-app', $context->clientId);
        self::assertSame('user-1', $context->subject());
        self::assertTrue($context->hasScope('read'));
        self::assertFalse($context->hasScope('admin'));
        self::assertFalse($context->isClientCredentials());
    }

    #[Test]
    public function bearerSchemeIsCaseInsensitiveAndResourceServerAliasWorks(): void
    {
        [$rawToken, $options, $accessTokens] = $this->issueToken();
        $middleware = new ResourceServerMiddleware($accessTokens, $options, ['read']);
        $handler = new RecordingHandler();

        $response = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'bEaReR ' . $rawToken,
        ]), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($handler->request);
    }

    #[Test]
    public function optionsRequiredScopesFallbackIsUsed(): void
    {
        $options = new ServerOptions(clock: $this->clock(), requiredScopes: ['admin']);
        [$rawToken, ] = $this->issueToken(['read']);
        $accessTokens = new \Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore($this->clock());
        $issued = (new \Renesans\OAuth2\Server\Token\TokenService(
            $accessTokens,
            new \Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore($this->clock()),
            new ServerOptions(clock: $this->clock()),
        ))->issueAccessToken('web-app', 'user-1', ScopeSet::fromString('read'));

        $middleware = new BearerTokenMiddleware($accessTokens, $options);
        $response = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $issued->value,
        ]), new RecordingHandler());

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('insufficient_scope', $this->decodeJson($response)['error']);
        self::assertStringContainsString('error="insufficient_scope"', $response->getHeaderLine('WWW-Authenticate'));
        self::assertStringContainsString('scope="admin"', $response->getHeaderLine('WWW-Authenticate'));

        $valid = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $rawToken,
        ]), new RecordingHandler());
        self::assertSame(401, $valid->getStatusCode());
    }

    #[Test]
    public function missingAndMalformedAuthorizationHeadersReturnInvalidRequest(): void
    {
        [$rawToken, $options, $accessTokens] = $this->issueToken();
        $middleware = new BearerTokenMiddleware($accessTokens, $options);

        $missing = $middleware->process(new ServerRequest('GET', 'https://api.example.com/'), new RecordingHandler());
        self::assertSame(401, $missing->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($missing)['error']);
        self::assertStringContainsString('Bearer', $missing->getHeaderLine('WWW-Authenticate'));
        self::assertStringContainsString('error="invalid_request"', $missing->getHeaderLine('WWW-Authenticate'));
        self::assertSame('no-store', $missing->getHeaderLine('Cache-Control'));

        $wrongScheme = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Basic ' . base64_encode('a:b'),
        ]), new RecordingHandler());
        self::assertSame(401, $wrongScheme->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($wrongScheme)['error']);

        $malformed = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer',
        ]), new RecordingHandler());
        self::assertSame(401, $malformed->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($malformed)['error']);

        $emptyHeader = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => '   ',
        ]), new RecordingHandler());
        self::assertSame(401, $emptyHeader->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($emptyHeader)['error']);

        $multiple = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => ['Bearer a', 'Bearer b'],
        ]), new RecordingHandler());
        self::assertSame(401, $multiple->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($multiple)['error']);

        $mixed = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => ['Bearer ' . $rawToken, 'Basic abc'],
        ]), new RecordingHandler());
        self::assertSame(401, $mixed->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($mixed)['error']);
    }

    #[Test]
    public function unknownExpiredAndRevokedTokensReturnInvalidToken(): void
    {
        [$rawToken, $options, $accessTokens] = $this->issueToken();
        $middleware = new BearerTokenMiddleware($accessTokens, $options);

        $unknown = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer unknown-token',
        ]), new RecordingHandler());
        self::assertSame(401, $unknown->getStatusCode());
        self::assertSame('invalid_token', $this->decodeJson($unknown)['error']);
        self::assertStringContainsString('error="invalid_token"', $unknown->getHeaderLine('WWW-Authenticate'));

        $accessTokens->revokeByToken($rawToken);
        $revoked = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $rawToken,
        ]), new RecordingHandler());
        self::assertSame(401, $revoked->getStatusCode());
        self::assertSame('invalid_token', $this->decodeJson($revoked)['error']);

        [$expiringToken, $options2, $accessTokens2] = $this->issueToken();
        $this->now += 3601;
        $expiredMiddleware = new BearerTokenMiddleware($accessTokens2, $options2);
        $expired = $expiredMiddleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $expiringToken,
        ]), new RecordingHandler());
        self::assertSame(401, $expired->getStatusCode());
        self::assertSame('invalid_token', $this->decodeJson($expired)['error']);
    }

    #[Test]
    public function insufficientScopeReturns403WithScopeChallenge(): void
    {
        [$rawToken, $options, $accessTokens] = $this->issueToken(['read']);
        $middleware = new BearerTokenMiddleware($accessTokens, $options, ['read', 'write']);

        $response = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $rawToken,
        ]), new RecordingHandler());

        self::assertSame(403, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertSame('insufficient_scope', $body['error']);
        $challenge = $response->getHeaderLine('WWW-Authenticate');
        self::assertStringContainsString('Bearer', $challenge);
        self::assertStringContainsString('error="insufficient_scope"', $challenge);
        self::assertStringContainsString('scope="read write"', $challenge);
    }

    #[Test]
    public function clientCredentialsTokenProducesContextWithoutUser(): void
    {
        $options = new ServerOptions(clock: $this->clock());
        [$server, , , $accessTokens, , ] = $this->createDefaults($options);
        $issued = $server->tokenService()->issueAccessToken('service', null, ScopeSet::fromString('read'));
        $middleware = new BearerTokenMiddleware($accessTokens, $options, ['read']);
        $handler = new RecordingHandler();

        $response = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => 'Bearer ' . $issued->value,
        ]), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($handler->request);
        $context = $handler->request->getAttribute(AccessTokenContext::class);
        self::assertInstanceOf(AccessTokenContext::class, $context);
        self::assertNull($context->userId);
        self::assertSame('service', $context->clientId);
        self::assertSame('service', $context->subject());
        self::assertTrue($context->isClientCredentials());
        self::assertSame('service', $issued->token->subject());
    }

    #[Test]
    public function bearerHeaderAcceptsExtraWhitespaceAndIgnoresBlankHeaders(): void
    {
        [$rawToken, $options, $accessTokens] = $this->issueToken(['read']);
        $middleware = new BearerTokenMiddleware($accessTokens, $options, ['read']);
        $handler = new RecordingHandler();

        $response = $middleware->process(new ServerRequest('GET', 'https://api.example.com/', [
            'Authorization' => ['  ', "bEaReR\t  " . $rawToken],
        ]), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($handler->request);
    }
}
