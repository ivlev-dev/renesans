<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Endpoint;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Security\ClientAuthenticator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;
use Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface;
use Renesans\OAuth2\Server\Support\FormParser;
use Renesans\OAuth2\Server\Support\ResponseFactory;
use Renesans\OAuth2\Server\Token\TokenService;

final class RevocationEndpoint implements RequestHandlerInterface
{
    private readonly ClientAuthenticator $authenticator;

    private readonly TokenService $tokens;

    public function __construct(
        ClientStoreInterface $clients,
        private readonly AccessTokenStoreInterface $accessTokens,
        private readonly RefreshTokenStoreInterface $refreshTokens,
        private readonly ServerOptions $options = new ServerOptions(),
    ) {
        $this->authenticator = new ClientAuthenticator($clients);
        $this->tokens = new TokenService($accessTokens, $refreshTokens, $this->options);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $params = FormParser::parseBody($request);
            $client = $this->authenticator->authenticate($request, $params);
            $rawToken = $params['token'] ?? '';

            if ($rawToken === '') {
                throw new InvalidRequestException('Missing token');
            }

            $hint = $params['token_type_hint'] ?? null;

            if ($hint === 'refresh_token') {
                if (!$this->revokeRefresh($client, $rawToken)) {
                    $this->revokeAccess($client, $rawToken);
                }
            } elseif ($hint === 'access_token') {
                if (!$this->revokeAccess($client, $rawToken)) {
                    $this->revokeRefresh($client, $rawToken);
                }
            } elseif (!$this->revokeAccess($client, $rawToken)) {
                $this->revokeRefresh($client, $rawToken);
            }

            return ResponseFactory::empty(200);
        } catch (OAuth2Exception $exception) {
            return ResponseFactory::oauthError($exception);
        }
    }

    private function revokeAccess(Client $client, string $rawToken): bool
    {
        $token = $this->tokens->resolveAccessToken($rawToken);

        if ($token === null) {
            return false;
        }

        if ($token->clientId !== $client->clientId) {
            return true;
        }

        $this->accessTokens->revokeByHash($token->tokenHash);

        return true;
    }

    private function revokeRefresh(Client $client, string $rawToken): bool
    {
        $token = $this->refreshTokens->findByToken($rawToken);

        if ($token === null) {
            return false;
        }

        if ($token->clientId !== $client->clientId) {
            return true;
        }

        $this->refreshTokens->revokeByHash($token->tokenHash);
        $this->accessTokens->revokeFamily($token->familyId);

        return true;
    }
}
