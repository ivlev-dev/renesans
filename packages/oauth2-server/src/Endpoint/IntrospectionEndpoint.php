<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Endpoint;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\Exception\UnauthorizedClientException;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Security\ClientAuthenticator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;
use Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface;
use Renesans\OAuth2\Server\Support\FormParser;
use Renesans\OAuth2\Server\Support\ResponseFactory;
use Renesans\OAuth2\Server\Token\TokenService;

final class IntrospectionEndpoint implements RequestHandlerInterface
{
    private readonly ClientAuthenticator $authenticator;

    private readonly TokenService $tokens;

    public function __construct(
        ClientStoreInterface $clients,
        AccessTokenStoreInterface $accessTokens,
        private readonly RefreshTokenStoreInterface $refreshTokens,
        private readonly ServerOptions $options = new ServerOptions(),
    ) {
        $this->authenticator = new ClientAuthenticator($clients, $this->options->clientSecretPepper);
        $this->tokens = new TokenService($accessTokens, $refreshTokens, $this->options);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $params = FormParser::parseBody($request);
            $client = $this->authenticator->authenticate($request, $params);

            if (
                $this->options->introspectionClients === null
                || !in_array($client->clientId, $this->options->introspectionClients, true)
            ) {
                throw new UnauthorizedClientException(
                    'Client is not authorized to introspect tokens',
                    403,
                );
            }

            $rawToken = $params['token'] ?? '';

            if ($rawToken === '') {
                throw new InvalidRequestException('Missing token');
            }

            $hint = $params['token_type_hint'] ?? null;
            $access = null;
            $refresh = null;

            if ($hint === 'refresh_token') {
                $refresh = $this->refreshTokens->findByToken($rawToken);

                if ($refresh === null) {
                    $access = $this->tokens->resolveAccessToken($rawToken);
                }
            } else {
                $access = $this->tokens->resolveAccessToken($rawToken);

                if ($access === null) {
                    $refresh = $this->refreshTokens->findByToken($rawToken);
                }
            }

            $now = $this->options->now();

            if ($access !== null) {
                if (!$access->isUsable($now)) {
                    return ResponseFactory::json(['active' => false]);
                }

                if ($access->clientId !== $client->clientId && !$this->options->introspectionAllowCrossClient) {
                    return ResponseFactory::json(['active' => false]);
                }

                return ResponseFactory::json($this->accessData($access));
            }

            if ($refresh !== null) {
                if (!$refresh->isUsable($now)) {
                    return ResponseFactory::json(['active' => false]);
                }

                if ($refresh->clientId !== $client->clientId && !$this->options->introspectionAllowCrossClient) {
                    return ResponseFactory::json(['active' => false]);
                }

                return ResponseFactory::json($this->refreshData($refresh));
            }

            return ResponseFactory::json(['active' => false]);
        } catch (OAuth2Exception $exception) {
            return ResponseFactory::oauthError($exception);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function accessData(AccessToken $token): array
    {
        $data = [
            'active' => true,
            'scope' => $token->scopes->toString(),
            'client_id' => $token->clientId,
            'sub' => $token->subject(),
            'token_type' => $token->tokenType,
            'exp' => $token->expiresAt,
            'iat' => $token->createdAt,
            'nbf' => $token->createdAt,
        ];

        if ($token->userId !== null) {
            $data['username'] = $token->userId;
        }

        if ($this->options->issuer !== null) {
            $data['iss'] = $this->options->issuer;
            $data['aud'] = $this->options->issuer;
        }

        if ($token->jti !== null) {
            $data['jti'] = $token->jti;
        }

        if ($token->dpopJkt !== null) {
            $data['cnf'] = ['jkt' => $token->dpopJkt];
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function refreshData(RefreshToken $token): array
    {
        $data = [
            'active' => true,
            'scope' => $token->scopes->toString(),
            'client_id' => $token->clientId,
            'sub' => $token->userId ?? $token->clientId,
            'exp' => $token->expiresAt,
            'iat' => $token->createdAt,
            'nbf' => $token->createdAt,
        ];

        if ($token->userId !== null) {
            $data['username'] = $token->userId;
        }

        if ($this->options->issuer !== null) {
            $data['iss'] = $this->options->issuer;
            $data['aud'] = $this->options->issuer;
        }

        return $data;
    }
}
