<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests\Support;

use Closure;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Authorization\AuthorizationResponse;
use Renesans\OAuth2\Server\Authorization\AuthorizationService;
use Renesans\OAuth2\Server\Endpoint\IntrospectionEndpoint;
use Renesans\OAuth2\Server\Endpoint\RevocationEndpoint;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;
use Renesans\OAuth2\Server\Store\AuthorizationCodeStoreInterface;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface;

abstract class OAuthTestCase extends TestCase
{
    protected int $now = 1_700_000_000;

    protected function clock(): Closure
    {
        return function (): int {
            return $this->now;
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJson(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        $result = [];

        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $headers
     */
    protected function formPost(array $params, array $headers = []): ServerRequest
    {
        $headers += ['Content-Type' => 'application/x-www-form-urlencoded'];

        return new ServerRequest(
            'POST',
            'https://auth.example.com/token',
            $headers,
            http_build_query($params),
        );
    }

    protected function basicHeader(string $clientId, string $secret, bool $urlEncode = true): string
    {
        $id = $urlEncode ? urlencode($clientId) : $clientId;
        $pass = $urlEncode ? urlencode($secret) : $secret;

        return 'Basic ' . base64_encode($id . ':' . $pass);
    }

    /**
     * @param array<string, string> $params
     */
    protected function tokenRequest(array $params, ?string $clientId = null, ?string $secret = null): ServerRequest
    {
        $headers = [];

        if ($clientId !== null) {
            $headers['Authorization'] = $this->basicHeader($clientId, $secret ?? '');
        }

        return $this->formPost($params, $headers);
    }

    /**
     * @return array{0: OAuth2Server, 1: InMemoryClientStore, 2: InMemoryAuthorizationCodeStore, 3: InMemoryAccessTokenStore, 4: InMemoryRefreshTokenStore, 5: ServerOptions}
     */
    protected function createDefaults(?ServerOptions $options = null): array
    {
        $options ??= new ServerOptions(clock: $this->clock());
        $clients = new InMemoryClientStore();
        $clients->addClient(Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback'],
            ['openid', 'profile', 'email'],
            ['authorization_code', 'refresh_token'],
            'Web App',
        ));
        $clients->addClient(Client::confidential(
            'encoded client',
            'p@ss word&+',
            ['https://encoded.example/callback'],
            ['read'],
            ['authorization_code'],
            'Encoded Client',
        ));
        $clients->addClient(Client::confidential(
            'service',
            'service-secret',
            [],
            ['read', 'write', 'admin'],
            ['client_credentials'],
            'Service',
        ));
        $clients->addClient(Client::public(
            'spa',
            ['https://spa.example/callback'],
            ['read', 'write'],
            ['authorization_code', 'refresh_token'],
            'SPA',
        ));
        $codes = new InMemoryAuthorizationCodeStore($this->clock());
        $accessTokens = new InMemoryAccessTokenStore($this->clock());
        $refreshTokens = new InMemoryRefreshTokenStore($this->clock());
        $server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $options);

        return [$server, $clients, $codes, $accessTokens, $refreshTokens, $options];
    }

    protected function tokenEndpoint(
        ClientStoreInterface $clients,
        AuthorizationCodeStoreInterface $codes,
        AccessTokenStoreInterface $accessTokens,
        RefreshTokenStoreInterface $refreshTokens,
        ServerOptions $options,
    ): TokenEndpoint {
        return new TokenEndpoint($clients, $codes, $accessTokens, $refreshTokens, $options);
    }

    protected function authorizationEndpoint(
        ClientStoreInterface $clients,
        AuthorizationCodeStoreInterface $codes,
        ServerOptions $options,
        string $userId = 'user-1',
    ): AuthorizationEndpoint {
        $service = new AuthorizationService($codes, $options);

        return new AuthorizationEndpoint(
            $clients,
            $options,
            static function (AuthorizationRequest $request) use ($service, $userId): AuthorizationResponse {
                return $service->approve($request, $userId);
            },
        );
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    protected function authorizeQuery(array $overrides = []): array
    {
        return $overrides + [
            'response_type' => 'code',
            'client_id' => 'web-app',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid profile',
            'state' => 'state-123',
        ];
    }

    /**
     * @param array<string, string> $overrides
     */
    protected function authorizeRequest(array $overrides = []): ServerRequest
    {
        return new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query($this->authorizeQuery($overrides)),
        );
    }

    /**
     * @param array<string, string> $overrides
     * @return array{code: string, location: string}
     */
    protected function obtainAuthorizationCode(
        AuthorizationEndpoint $endpoint,
        array $overrides = [],
    ): array {
        $response = $endpoint->handle($this->authorizeRequest($overrides));
        self::assertSame(302, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        $query = parse_url($location, PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $parsed);
        self::assertArrayHasKey('code', $parsed);
        self::assertIsString($parsed['code']);

        return ['code' => $parsed['code'], 'location' => $location];
    }

    /**
     * @param array<string, string> $authOverrides
     * @param array<string, string> $tokenOverrides
     * @return array<string, mixed>
     */
    protected function issueTokensViaCodeFlow(
        TokenEndpoint $tokenEndpoint,
        AuthorizationEndpoint $authorizationEndpoint,
        array $authOverrides = [],
        array $tokenOverrides = [],
        ?string $clientId = 'web-app',
        ?string $secret = 'app-secret',
    ): array {
        $obtained = $this->obtainAuthorizationCode($authorizationEndpoint, $authOverrides);
        $params = $tokenOverrides + [
            'grant_type' => 'authorization_code',
            'code' => $obtained['code'],
            'redirect_uri' => 'https://client.example/callback',
        ];
        $response = $tokenEndpoint->handle($this->tokenRequest($params, $clientId, $secret));
        self::assertSame(200, $response->getStatusCode());

        return $this->decodeJson($response);
    }

    protected function introspectionEndpoint(
        ClientStoreInterface $clients,
        AccessTokenStoreInterface $accessTokens,
        RefreshTokenStoreInterface $refreshTokens,
        ServerOptions $options,
    ): IntrospectionEndpoint {
        return new IntrospectionEndpoint($clients, $accessTokens, $refreshTokens, $options);
    }

    protected function revocationEndpoint(
        ClientStoreInterface $clients,
        AccessTokenStoreInterface $accessTokens,
        RefreshTokenStoreInterface $refreshTokens,
        ServerOptions $options,
    ): RevocationEndpoint {
        return new RevocationEndpoint($clients, $accessTokens, $refreshTokens, $options);
    }
}
