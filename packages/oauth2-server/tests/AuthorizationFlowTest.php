<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\ServerRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Authorization\AuthorizationResponse;
use Renesans\OAuth2\Server\Authorization\AuthorizationService;
use Renesans\OAuth2\Server\Authorization\DecisionAuthorizationHandler;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\Pkce;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;

final class AuthorizationFlowTest extends OAuthTestCase
{
    #[Test]
    public function authorizationCodeFlowWithConfidentialClientAndPkceS256(): void
    {
        [$server, $clients, $codes, $accessTokens, $refreshTokens, $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $verifier = str_repeat('v', 64);
        $challenge = Pkce::challengeFromVerifier($verifier);

        $authResponse = $auth->handle($this->authorizeRequest([
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'nonce' => 'nonce-1',
        ]));
        self::assertSame(302, $authResponse->getStatusCode());
        self::assertSame('no-store', $authResponse->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $authResponse->getHeaderLine('Pragma'));

        $location = $authResponse->getHeaderLine('Location');
        self::assertStringStartsWith('https://client.example/callback?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertIsString($query['code']);
        self::assertSame('state-123', $query['state']);
        self::assertSame(1, $codes->count());
        self::assertNull($codes->find($query['code']));
        $storedCode = $codes->find(TokenGenerator::hash($query['code']));
        self::assertNotNull($storedCode);
        self::assertSame('user-1', $storedCode->userId);
        self::assertSame('nonce-1', $storedCode->nonce);
        self::assertSame($challenge, $storedCode->codeChallenge);
        self::assertSame('S256', $storedCode->codeChallengeMethod);

        $tokenResponse = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => 'https://client.example/callback',
            'code_verifier' => $verifier,
        ], 'web-app', 'app-secret'));

        self::assertSame(200, $tokenResponse->getStatusCode());
        self::assertSame('no-store', $tokenResponse->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $tokenResponse->getHeaderLine('Pragma'));
        self::assertStringContainsString('application/json', $tokenResponse->getHeaderLine('Content-Type'));

        $body = $this->decodeJson($tokenResponse);
        self::assertIsString($body['access_token']);
        self::assertSame('Bearer', $body['token_type']);
        self::assertSame(3600, $body['expires_in']);
        self::assertIsString($body['refresh_token']);
        self::assertSame('openid profile', $body['scope']);
        self::assertNotSame($body['access_token'], $body['refresh_token']);
        self::assertStringNotContainsString('.', $body['access_token']);

        $access = $accessTokens->findByToken($body['access_token']);
        self::assertNotNull($access);
        self::assertSame(TokenGenerator::hash($body['access_token']), $access->tokenHash);
        self::assertNotSame($body['access_token'], $access->tokenHash);
        self::assertSame('user-1', $access->userId);
        self::assertSame('web-app', $access->clientId);
        self::assertSame('openid profile', $access->scopes->toString());
        self::assertSame(1, $accessTokens->count());
        self::assertSame(1, $refreshTokens->count());
    }

    #[Test]
    public function codeIsSingleUse(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $obtained = $this->obtainAuthorizationCode($auth);
        $params = [
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://client.example/callback',
        ];

        $first = $token->handle($this->tokenRequest($params, 'web-app', 'app-secret'));
        self::assertSame(200, $first->getStatusCode());

        $replay = $token->handle($this->tokenRequest($params, 'web-app', 'app-secret'));
        self::assertSame(400, $replay->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($replay)['error']);
    }

    #[Test]
    public function wrongVerifierIsRejectedAndDoesNotConsumeCode(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $verifier = str_repeat('v', 64);
        $obtained = $this->obtainAuthorizationCode($auth, [
            'code_challenge' => Pkce::challengeFromVerifier($verifier),
            'code_challenge_method' => 'S256',
        ]);

        $base = [
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://client.example/callback',
        ];

        $bad = $token->handle($this->tokenRequest($base + ['code_verifier' => str_repeat('x', 64)], 'web-app', 'app-secret'));
        self::assertSame(400, $bad->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($bad)['error']);

        $missing = $token->handle($this->tokenRequest($base, 'web-app', 'app-secret'));
        self::assertSame(400, $missing->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($missing)['error']);

        $good = $token->handle($this->tokenRequest($base + ['code_verifier' => $verifier], 'web-app', 'app-secret'));
        self::assertSame(200, $good->getStatusCode());
    }

    #[Test]
    public function expiredCodeIsRejectedWithCustomClock(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $obtained = $this->obtainAuthorizationCode($auth);

        $this->now += 601;

        $response = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://client.example/callback',
        ], 'web-app', 'app-secret'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($response)['error']);
        self::assertSame(0, $codes->count());
    }

    #[Test]
    public function redirectUriMustMatchExactlyAtTokenEndpoint(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $obtained = $this->obtainAuthorizationCode($auth);

        foreach (['https://client.example/callback/', 'https://client.example/callback?x=1', 'https://evil.example/callback'] as $redirectUri) {
            $response = $token->handle($this->tokenRequest([
                'grant_type' => 'authorization_code',
                'code' => $obtained['code'],
                'redirect_uri' => $redirectUri,
            ], 'web-app', 'app-secret'));

            self::assertSame(400, $response->getStatusCode());
            self::assertSame('invalid_grant', $this->decodeJson($response)['error']);
        }

        $missing = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $missing->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($missing)['error']);
    }

    #[Test]
    public function codeIsBoundToClient(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $obtained = $this->obtainAuthorizationCode($auth);

        $response = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://encoded.example/callback',
        ], 'encoded client', 'p@ss word&+'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($response)['error']);
    }

    #[Test]
    public function basicCredentialsAreUrlDecoded(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $obtained = $this->obtainAuthorizationCode($auth, [
            'client_id' => 'encoded client',
            'redirect_uri' => 'https://encoded.example/callback',
            'scope' => 'read',
        ]);

        $response = $token->handle(new ServerRequest(
            'POST',
            'https://auth.example.com/token',
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Authorization' => $this->basicHeader('encoded client', 'p@ss word&+'),
            ],
            http_build_query([
                'grant_type' => 'authorization_code',
                'code' => $obtained['code'],
                'redirect_uri' => 'https://encoded.example/callback',
            ]),
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('read', $this->decodeJson($response)['scope']);
    }

    #[Test]
    public function confidentialClientCanAuthenticateWithFormCredentials(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $clients->addClient(\Renesans\OAuth2\Server\Model\Client::confidential(
            'form-app',
            'form-secret',
            ['https://form.example/callback'],
            ['read'],
            ['authorization_code'],
            'Form App',
            'client_secret_post',
        ));
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $obtained = $this->obtainAuthorizationCode($auth, [
            'client_id' => 'form-app',
            'redirect_uri' => 'https://form.example/callback',
            'scope' => 'read',
        ]);

        $response = $token->handle($this->formPost([
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://form.example/callback',
            'client_id' => 'form-app',
            'client_secret' => 'form-secret',
        ]));

        self::assertSame(200, $response->getStatusCode());

        $basicRejected = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://form.example/callback',
        ], 'form-app', 'form-secret'));
        self::assertSame(401, $basicRejected->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($basicRejected)['error']);

        $obtainedBasic = $this->obtainAuthorizationCode($auth);
        $postRejected = $token->handle($this->formPost([
            'grant_type' => 'authorization_code',
            'code' => $obtainedBasic['code'],
            'redirect_uri' => 'https://client.example/callback',
            'client_id' => 'web-app',
            'client_secret' => 'app-secret',
        ]));
        self::assertSame(401, $postRejected->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($postRejected)['error']);
    }

    #[Test]
    public function invalidClientAuthenticationReturns401WithBasicChallenge(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $obtained = $this->obtainAuthorizationCode($auth);
        $params = [
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://client.example/callback',
        ];

        $wrongSecret = $token->handle($this->tokenRequest($params, 'web-app', 'wrong'));
        self::assertSame(401, $wrongSecret->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($wrongSecret)['error']);
        self::assertSame('Basic realm="oauth2"', $wrongSecret->getHeaderLine('WWW-Authenticate'));
        self::assertSame('no-store', $wrongSecret->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $wrongSecret->getHeaderLine('Pragma'));

        $unknown = $token->handle($this->tokenRequest($params, 'ghost', 'secret'));
        self::assertSame(401, $unknown->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($unknown)['error']);

        $malformed = $token->handle($this->formPost($params, ['Authorization' => 'Basic !!!']));
        self::assertSame(401, $malformed->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($malformed)['error']);

        $wrongScheme = $token->handle($this->formPost($params, ['Authorization' => 'Bearer something']));
        self::assertSame(401, $wrongScheme->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($wrongScheme)['error']);

        $noCredentials = $token->handle($this->formPost($params));
        self::assertSame(401, $noCredentials->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($noCredentials)['error']);
    }

    #[Test]
    public function multipleClientAuthenticationMethodsAreRejected(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $obtained = $this->obtainAuthorizationCode($auth);

        $response = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://client.example/callback',
            'client_id' => 'web-app',
        ], 'web-app', 'app-secret'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($response)['error']);
    }

    #[Test]
    public function publicClientRequiresPkceAndWorksWithoutSecret(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();

        $missing = $auth->handle($this->authorizeRequest([
            'client_id' => 'spa',
            'redirect_uri' => 'https://spa.example/callback',
            'scope' => 'read',
            'state' => 'spa-state',
        ]));
        self::assertSame(302, $missing->getStatusCode());
        parse_str((string) parse_url($missing->getHeaderLine('Location'), PHP_URL_QUERY), $errorQuery);
        self::assertSame('invalid_request', $errorQuery['error']);
        self::assertSame('spa-state', $errorQuery['state']);
        self::assertArrayNotHasKey('code', $errorQuery);

        $verifier = str_repeat('a', 50);
        $obtained = $this->obtainAuthorizationCode($auth, [
            'client_id' => 'spa',
            'redirect_uri' => 'https://spa.example/callback',
            'scope' => 'read',
            'state' => 'spa-state',
            'code_challenge' => Pkce::challengeFromVerifier($verifier),
            'code_challenge_method' => 'S256',
        ]);

        $noVerifier = $token->handle($this->formPost([
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://spa.example/callback',
            'client_id' => 'spa',
        ]));
        self::assertSame(400, $noVerifier->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($noVerifier)['error']);

        $withSecret = $token->handle($this->formPost([
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://spa.example/callback',
            'client_id' => 'spa',
            'client_secret' => 'unexpected',
        ]));
        self::assertSame(401, $withSecret->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($withSecret)['error']);

        $good = $token->handle($this->formPost([
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://spa.example/callback',
            'client_id' => 'spa',
            'code_verifier' => $verifier,
        ]));
        self::assertSame(200, $good->getStatusCode());
        $body = $this->decodeJson($good);
        self::assertSame('read', $body['scope']);
        self::assertSame('Bearer', $body['token_type']);
        self::assertIsString($body['refresh_token']);
    }

    #[Test]
    public function pkceRequiresExplicitMethodAndPlainIsDisabledByDefault(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $verifier = str_repeat('p', 48);

        $missingMethod = $auth->handle($this->authorizeRequest([
            'code_challenge' => $verifier,
        ]));
        self::assertSame(302, $missingMethod->getStatusCode());
        parse_str((string) parse_url($missingMethod->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        self::assertSame('invalid_request', $query['error']);

        $plainDefault = $auth->handle($this->authorizeRequest([
            'code_challenge' => $verifier,
            'code_challenge_method' => 'plain',
        ]));
        self::assertSame(302, $plainDefault->getStatusCode());
        parse_str((string) parse_url($plainDefault->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        self::assertSame('invalid_request', $query['error']);

        $s256Verifier = str_repeat('v', 64);
        $s256 = $this->obtainAuthorizationCode($auth, [
            'code_challenge' => Pkce::challengeFromVerifier($s256Verifier),
            'code_challenge_method' => 'S256',
        ]);
        $s256Response = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $s256['code'],
            'redirect_uri' => 'https://client.example/callback',
            'code_verifier' => $s256Verifier,
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $s256Response->getStatusCode());

        $permissiveOptions = new ServerOptions(clock: $this->clock(), allowPlainPkce: true);
        [$permissiveServer, $permissiveClients, $permissiveCodes] = $this->createDefaults($permissiveOptions);
        $permissiveAuth = $this->authorizationEndpoint($permissiveClients, $permissiveCodes, $permissiveOptions);
        $obtained = $this->obtainAuthorizationCode($permissiveAuth, [
            'code_challenge' => $verifier,
            'code_challenge_method' => 'plain',
        ]);
        $response = $permissiveServer->tokenEndpoint()->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://client.example/callback',
            'code_verifier' => $verifier,
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function authorizationEndpointRejectsInvalidRedirectDirectlyWithoutRedirecting(): void
    {
        [, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);

        $cases = [
            ['client_id' => 'ghost'],
            ['redirect_uri' => 'https://evil.example/callback'],
            ['redirect_uri' => 'https://client.example/callback/'],
            ['client_id' => ''],
            ['redirect_uri' => ''],
        ];

        foreach ($cases as $override) {
            $response = $auth->handle($this->authorizeRequest($override));
            self::assertSame(400, $response->getStatusCode());
            self::assertSame('', $response->getHeaderLine('Location'));
            self::assertSame('invalid_request', $this->decodeJson($response)['error']);
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        }

        $missingClientId = $auth->handle(new ServerRequest('GET', 'https://auth.example.com/authorize?response_type=code'));
        self::assertSame(400, $missingClientId->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($missingClientId)['error']);

        $post = $auth->handle(new ServerRequest('POST', 'https://auth.example.com/authorize?response_type=code'));
        self::assertSame(400, $post->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($post)['error']);

        $arrayParam = $auth->handle(new ServerRequest('GET', 'https://auth.example.com/authorize?client_id[]=x'));
        self::assertSame(400, $arrayParam->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($arrayParam)['error']);
    }

    #[Test]
    public function authorizationEndpointRedirectsProtocolErrorsWithState(): void
    {
        [, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);

        $cases = [
            ['response_type' => 'token', 'error' => 'unsupported_response_type'],
            ['response_type' => '', 'error' => 'invalid_request'],
            ['scope' => 'admin', 'error' => 'invalid_scope'],
            ['scope' => 'read,profile', 'error' => 'invalid_scope'],
            ['code_challenge' => 'short', 'code_challenge_method' => 'S256', 'error' => 'invalid_request'],
            ['code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'unknown', 'error' => 'invalid_request'],
            ['code_challenge_method' => 'S256', 'error' => 'invalid_request'],
        ];

        foreach ($cases as $case) {
            $expectedError = $case['error'];
            unset($case['error']);
            $response = $auth->handle($this->authorizeRequest($case));
            self::assertSame(302, $response->getStatusCode());
            self::assertStringStartsWith('https://client.example/callback?', $response->getHeaderLine('Location'));
            parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $query);
            self::assertSame($expectedError, $query['error']);
            self::assertSame('state-123', $query['state']);
            self::assertArrayNotHasKey('code', $query);
        }
    }

    #[Test]
    public function authorizationEndpointDelegatesToDecisionCallableAndSupportsDenyAndNarrowing(): void
    {
        [, $clients, $codes, , , $options] = $this->createDefaults();
        $service = new AuthorizationService($codes, $options);
        $seen = null;
        $auth = new AuthorizationEndpoint(
            $clients,
            $options,
            new DecisionAuthorizationHandler(
                static function (AuthorizationRequest $request) use (&$seen): AuthorizationRequestResult {
                    $seen = $request;

                    return AuthorizationRequestResult::approve('user-42', ScopeSet::fromString('profile'), 1234);
                },
                $service,
            ),
        );

        $response = $auth->handle($this->authorizeRequest([
            'scope' => 'openid profile',
            'nonce' => 'n-2',
            'prompt' => 'consent',
        ]));
        self::assertSame(302, $response->getStatusCode());
        self::assertInstanceOf(AuthorizationRequest::class, $seen);
        self::assertSame('web-app', $seen->client->clientId);
        self::assertSame('n-2', $seen->nonce);
        self::assertSame('consent', $seen->prompt);
        self::assertSame('openid profile', $seen->scopes->toString());

        $query = [];
        parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        $code = $query['code'] ?? null;
        self::assertIsString($code);
        $stored = $codes->find(TokenGenerator::hash($code));
        self::assertNotNull($stored);
        self::assertSame('user-42', $stored->userId);
        self::assertSame('profile', $stored->scopes->toString());
        self::assertSame(1234, $stored->authTime);

        $deny = new AuthorizationEndpoint(
            $clients,
            $options,
            new DecisionAuthorizationHandler(
                static fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::deny('access_denied', 'User denied'),
                $service,
            ),
        );
        $denyResponse = $deny->handle($this->authorizeRequest());
        self::assertSame(302, $denyResponse->getStatusCode());
        parse_str((string) parse_url($denyResponse->getHeaderLine('Location'), PHP_URL_QUERY), $denyQuery);
        self::assertSame('access_denied', $denyQuery['error']);
        self::assertSame('User denied', $denyQuery['error_description']);
        self::assertSame('state-123', $denyQuery['state']);

        $callable = new AuthorizationEndpoint(
            $clients,
            $options,
            static fn (AuthorizationRequest $request): AuthorizationResponse => AuthorizationResponse::success($request->redirectUri, 'raw-code', $request->state),
        );
        $callableResponse = $callable->handle($this->authorizeRequest());
        self::assertSame(302, $callableResponse->getStatusCode());
        self::assertStringContainsString('code=raw-code', $callableResponse->getHeaderLine('Location'));
        self::assertStringContainsString('state=state-123', $callableResponse->getHeaderLine('Location'));

        $staticDecision = AuthorizationEndpoint::withDecision(
            $clients,
            $codes,
            $options,
            static fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-7'),
        );
        $staticResponse = $staticDecision->handle($this->authorizeRequest());
        self::assertSame(302, $staticResponse->getStatusCode());
    }

    #[Test]
    public function tokenEndpointValidatesMethodAndContentType(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $token = $server->tokenEndpoint();

        $get = $token->handle(new ServerRequest('GET', 'https://auth.example.com/token'));
        self::assertSame(400, $get->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($get)['error']);

        $json = $token->handle(new ServerRequest(
            'POST',
            'https://auth.example.com/token',
            ['Content-Type' => 'application/json'],
            '{"grant_type":"client_credentials"}',
        ));
        self::assertSame(400, $json->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($json)['error']);
    }
}
