<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\OAuth2\Server\Authorization\AuthorizationResponse;
use Renesans\OAuth2\Server\Authorization\AuthorizationService;
use Renesans\OAuth2\Server\Endpoint\IntrospectionEndpoint;
use Renesans\OAuth2\Server\Endpoint\RevocationEndpoint;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Exception\AccessDeniedException;
use Renesans\OAuth2\Server\Exception\InvalidClientException;
use Renesans\OAuth2\Server\Exception\InvalidGrantException;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\InvalidScopeException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\Exception\ServerErrorException;
use Renesans\OAuth2\Server\Exception\UnauthorizedClientException;
use Renesans\OAuth2\Server\Exception\UnsupportedGrantTypeException;
use Renesans\OAuth2\Server\Exception\UnsupportedResponseTypeException;
use Renesans\OAuth2\Server\OAuth2Options;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Support\ResponseFactory;
use Renesans\OAuth2\Server\Support\ServerMetadata;
use Renesans\OAuth2\Server\Support\UriHelper;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;
use Renesans\OAuth2\Server\Token\TokenService;

final class MetadataAndOptionsTest extends TestCase
{
    #[Test]
    public function optionsDefaultsAndCustomClock(): void
    {
        $options = new ServerOptions();
        self::assertInstanceOf(OAuth2Options::class, $options);
        self::assertNull($options->issuer);
        self::assertSame(3600, $options->accessTokenTtl);
        self::assertSame(2592000, $options->refreshTokenTtl);
        self::assertSame(600, $options->authorizationCodeTtl);
        self::assertTrue($options->enableRefreshRotation);
        self::assertNull($options->allowedScopes);
        self::assertFalse($options->allowPlainPkce);
        self::assertFalse($options->usesJwtAccessTokens());
        self::assertNull($options->jwtManager);
        self::assertNull($options->jwtAlgorithm);
        self::assertNull($options->introspectionClients);
        self::assertSame([], $options->requiredScopes);

        $now = 1234;
        $custom = new ServerOptions(
            issuer: 'https://auth.example.com',
            accessTokenTtl: 60,
            refreshTokenTtl: 120,
            authorizationCodeTtl: 30,
            enableRefreshRotation: false,
            allowedScopes: ['read', 'write'],
            clock: static function () use (&$now): int {
                return $now;
            },
            requiredScopes: ['read'],
            introspectionClients: ['api'],
        );
        self::assertSame(1234, $custom->now());
        $now = 1300;
        self::assertSame(1300, $custom->now());
        self::assertSame('https://auth.example.com', $custom->issuer);
        self::assertSame(60, $custom->accessTokenTtl);
        self::assertSame(['read', 'write'], $custom->allowedScopes);
        self::assertFalse($custom->enableRefreshRotation);
        self::assertSame(['read'], $custom->requiredScopes);
        self::assertSame(['api'], $custom->introspectionClients);
    }

    #[Test]
    public function optionsValidateInputs(): void
    {
        $cases = [
            static fn (): ServerOptions => new ServerOptions(accessTokenTtl: 0),
            static fn (): ServerOptions => new ServerOptions(refreshTokenTtl: 0),
            static fn (): ServerOptions => new ServerOptions(authorizationCodeTtl: -1),
            static fn (): ServerOptions => new ServerOptions(issuer: ''),
            static fn (): ServerOptions => new ServerOptions(allowedScopes: ['bad scope']),
            static fn (): ServerOptions => new ServerOptions(requiredScopes: ['']),
        ];

        foreach ($cases as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function serverMetadataSerializesDiscoveryDocument(): void
    {
        $metadata = new ServerMetadata(
            issuer: 'https://auth.example.com',
            authorizationEndpoint: 'https://auth.example.com/authorize',
            tokenEndpoint: 'https://auth.example.com/token',
            revocationEndpoint: 'https://auth.example.com/revoke',
            introspectionEndpoint: 'https://auth.example.com/introspect',
            jwksUri: 'https://auth.example.com/.well-known/jwks.json',
            scopesSupported: ['openid', 'profile'],
        );

        $data = $metadata->toArray();
        self::assertSame('https://auth.example.com', $data['issuer']);
        self::assertSame('https://auth.example.com/authorize', $data['authorization_endpoint']);
        self::assertSame('https://auth.example.com/token', $data['token_endpoint']);
        self::assertSame('https://auth.example.com/revoke', $data['revocation_endpoint']);
        self::assertSame('https://auth.example.com/introspect', $data['introspection_endpoint']);
        self::assertSame('https://auth.example.com/.well-known/jwks.json', $data['jwks_uri']);
        self::assertSame(['code'], $data['response_types_supported']);
        self::assertSame([
            'authorization_code',
            'refresh_token',
            'client_credentials',
            'urn:ietf:params:oauth:grant-type:device_code',
        ], $data['grant_types_supported']);
        self::assertSame(['client_secret_basic', 'client_secret_post', 'none'], $data['token_endpoint_auth_methods_supported']);
        self::assertSame(['S256'], $data['code_challenge_methods_supported']);
        self::assertFalse($data['request_parameter_supported']);
        self::assertFalse($data['request_uri_parameter_supported']);
        self::assertSame(['openid', 'profile'], $data['scopes_supported']);

        $decoded = json_decode($metadata->toJson(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($data, $decoded);

        $response = $metadata->toResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=3600', $response->getHeaderLine('Cache-Control'));
        self::assertSame($data, json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function serverMetadataOmitsOptionalFieldsAndValidatesRequiredFields(): void
    {
        $metadata = new ServerMetadata(
            issuer: 'https://auth.example.com',
            authorizationEndpoint: 'https://auth.example.com/authorize',
            tokenEndpoint: 'https://auth.example.com/token',
            responseTypes: ['code'],
            grantTypes: ['authorization_code'],
            tokenEndpointAuthMethods: ['client_secret_basic'],
            codeChallengeMethods: ['S256'],
        );

        $data = $metadata->toArray();
        self::assertArrayNotHasKey('revocation_endpoint', $data);
        self::assertArrayNotHasKey('introspection_endpoint', $data);
        self::assertArrayNotHasKey('jwks_uri', $data);
        self::assertArrayNotHasKey('scopes_supported', $data);
        self::assertSame(['authorization_code'], $data['grant_types_supported']);

        foreach ([
            ['', 'https://a.example/authorize', 'https://a.example/token'],
            ['https://a.example', '', 'https://a.example/token'],
            ['https://a.example', 'https://a.example/authorize', ''],
        ] as [$issuer, $authorize, $token]) {
            try {
                new ServerMetadata($issuer, $authorize, $token);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function exceptionHierarchyProvidesCodesStatusesAndHeaders(): void
    {
        $invalidClient = new InvalidClientException();
        self::assertInstanceOf(OAuth2Exception::class, $invalidClient);
        self::assertSame('invalid_client', $invalidClient->getError());
        self::assertSame(401, $invalidClient->getHttpStatus());
        self::assertSame('Basic realm="oauth2"', $invalidClient->getHeaders()['WWW-Authenticate'] ?? null);
        self::assertSame('Client authentication failed', $invalidClient->getErrorDescription());
        self::assertSame('Client authentication failed', $invalidClient->getMessage());

        $cases = [
            [new InvalidGrantException('bad grant'), 'invalid_grant', 400],
            [new InvalidRequestException('bad request'), 'invalid_request', 400],
            [new InvalidScopeException('bad scope'), 'invalid_scope', 400],
            [new UnauthorizedClientException(), 'unauthorized_client', 400],
            [new UnsupportedGrantTypeException(), 'unsupported_grant_type', 400],
            [new UnsupportedResponseTypeException(), 'unsupported_response_type', 400],
            [new AccessDeniedException(), 'access_denied', 403],
            [new ServerErrorException(), 'server_error', 500],
            [new OAuth2Exception('custom_error', 'desc', 418, ['X-Test' => '1']), 'custom_error', 418],
        ];

        foreach ($cases as [$exception, $error, $status]) {
            self::assertSame($error, $exception->getError());
            self::assertSame($status, $exception->getHttpStatus());
        }

        $custom = new OAuth2Exception('custom_error', 'desc', 418, ['X-Test' => '1']);
        self::assertSame(['X-Test' => '1'], $custom->getHeaders());
        self::assertSame('custom_error', (new OAuth2Exception('custom_error'))->getMessage());
    }

    #[Test]
    public function errorResponseIncludesStateAndHeaders(): void
    {
        $response = ResponseFactory::oauthError(
            new InvalidGrantException('The code is invalid'),
            'state-abc',
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $response->getHeaderLine('Pragma'));
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('invalid_grant', $data['error']);
        self::assertSame('The code is invalid', $data['error_description']);
        self::assertSame('state-abc', $data['state']);

        $clientError = ResponseFactory::oauthError(new InvalidClientException());
        self::assertSame(401, $clientError->getStatusCode());
        self::assertSame('Basic realm="oauth2"', $clientError->getHeaderLine('WWW-Authenticate'));
        $clientData = json_decode((string) $clientError->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('state', $clientData);

        $empty = ResponseFactory::empty(204, ['X-Custom' => 'yes']);
        self::assertSame(204, $empty->getStatusCode());
        self::assertSame('yes', $empty->getHeaderLine('X-Custom'));
        self::assertSame('no-store', $empty->getHeaderLine('Cache-Control'));

        $json = ResponseFactory::json(['a' => 1], 201, ['X-Custom' => 'yes']);
        self::assertSame(201, $json->getStatusCode());
        self::assertSame('no-store', $json->getHeaderLine('Cache-Control'));
        self::assertSame('{"a":1}', (string) $json->getBody());

        $redirect = ResponseFactory::redirect('https://client.example/cb?code=1');
        self::assertSame(302, $redirect->getStatusCode());
        self::assertSame('https://client.example/cb?code=1', $redirect->getHeaderLine('Location'));
        self::assertSame('no-store', $redirect->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function authorizationResponseBuildsRedirectsAndAppendsQuery(): void
    {
        $success = AuthorizationResponse::success('https://client.example/cb', 'code-1', 'state-1');
        self::assertSame('https://client.example/cb?code=code-1&state=state-1', $success->location);

        $successNoState = AuthorizationResponse::success('https://client.example/cb?existing=1', 'code-2');
        self::assertSame('https://client.example/cb?existing=1&code=code-2', $successNoState->location);

        $error = AuthorizationResponse::error('https://client.example/cb', 'access_denied', 'Denied by user', 'state-2');
        self::assertStringContainsString('error=access_denied', $error->location);
        self::assertStringContainsString('error_description=Denied%20by%20user', $error->location);
        self::assertStringContainsString('state=state-2', $error->location);

        $errorNoDescription = AuthorizationResponse::error('https://client.example/cb', 'invalid_request');
        self::assertSame('https://client.example/cb?error=invalid_request', $errorNoDescription->location);

        $redirect = AuthorizationResponse::redirect('https://client.example/cb?x=1');
        self::assertSame('https://client.example/cb?x=1', $redirect->location);

        self::assertSame(
            'https://client.example/cb?a=1&b=two%20words#frag',
            UriHelper::appendQuery('https://client.example/cb?a=1#frag', ['b' => 'two words']),
        );
        self::assertSame(
            'https://client.example/cb?x=1',
            UriHelper::appendQuery('https://client.example/cb?x=1', []),
        );
        self::assertSame(
            'https://client.example/cb?x=1&y=2',
            UriHelper::appendQuery('https://client.example/cb?x=1&', ['y' => '2']),
        );

        try {
            new AuthorizationResponse('');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            AuthorizationResponse::error('https://client.example/cb', '');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }
}

final class FacadeAndResponseFactoryTest extends OAuthTestCase
{
    #[Test]
    public function facadeWiresEndpointsAndMiddleware(): void
    {
        [$server, $clients, $codes, $accessTokens, $refreshTokens, $options] = $this->createDefaults();

        self::assertSame($options, $server->options());
        self::assertSame($clients, $server->clients());
        self::assertSame($codes, $server->authorizationCodes());
        self::assertSame($accessTokens, $server->accessTokens());
        self::assertSame($refreshTokens, $server->refreshTokens());
        self::assertInstanceOf(TokenService::class, $server->tokenService());
        self::assertInstanceOf(AuthorizationService::class, $server->authorizationService());
        self::assertInstanceOf(TokenEndpoint::class, $server->tokenEndpoint());
        self::assertInstanceOf(RevocationEndpoint::class, $server->revocationEndpoint());
        self::assertInstanceOf(IntrospectionEndpoint::class, $server->introspectionEndpoint());

        $server->authorizationEndpoint(
            static fn ($request): AuthorizationResponse => $server->authorizationService()->approve($request, 'user-9'),
        );

        $server->authorizationEndpointWithDecision(
            static fn ($request): \Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult => \Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult::approve('user-8'),
        );

        $server->bearerMiddleware(['read']);
        $server->bearerMiddleware(['read', 'write']);
        $server->bearerMiddleware(new \Renesans\OAuth2\Server\Model\ScopeSet(['read']));

        $metadata = $server->metadata(
            'https://auth.example.com',
            'https://auth.example.com/authorize',
            'https://auth.example.com/token',
            'https://auth.example.com/revoke',
            'https://auth.example.com/introspect',
            'https://auth.example.com/jwks',
            ['read'],
        );
        self::assertSame('https://auth.example.com', $metadata->issuer);
        self::assertSame(['read'], $metadata->scopesSupported);
    }
}
