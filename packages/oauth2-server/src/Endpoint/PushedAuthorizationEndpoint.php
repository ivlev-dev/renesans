<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Endpoint;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\InvalidScopeException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\Exception\UnsupportedResponseTypeException;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\PushedAuthorizationRequest;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\ClientAuthenticator;
use Renesans\OAuth2\Server\Security\InMemoryRateLimiter;
use Renesans\OAuth2\Server\Security\Pkce;
use Renesans\OAuth2\Server\Security\RateLimiterInterface;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;
use Renesans\OAuth2\Server\Store\PushedAuthorizationRequestStoreInterface;
use Renesans\OAuth2\Server\Support\FormParser;
use Renesans\OAuth2\Server\Support\ResponseFactory;

final class PushedAuthorizationEndpoint implements RequestHandlerInterface
{
    public const REQUEST_URI_PREFIX = 'urn:ietf:params:oauth:request_uri:';

    public const SUPPORTED_RESPONSE_MODES = [
        'query',
        'fragment',
        'form_post',
        'query.jwt',
        'fragment.jwt',
        'form_post.jwt',
        'jwt',
    ];

    private readonly ClientAuthenticator $authenticator;

    private readonly ?ScopeSet $allowedScopes;

    /**
     * @var \WeakMap<Client, ScopeSet>
     */
    private readonly \WeakMap $effectiveScopes;

    private readonly RateLimiterInterface $rateLimiter;

    public function __construct(
        ClientStoreInterface $clients,
        private readonly PushedAuthorizationRequestStoreInterface $requests,
        private readonly ServerOptions $options = new ServerOptions(),
        ?RateLimiterInterface $rateLimiter = null,
    ) {
        $this->authenticator = new ClientAuthenticator($clients, $this->options->clientSecretPepper);
        $this->rateLimiter = $rateLimiter ?? new InMemoryRateLimiter(60, 60, fn (): int => $this->options->now());
        $this->allowedScopes = $this->options->allowedScopes !== null
            ? ScopeSet::fromArray($this->options->allowedScopes)
            : null;
        $this->effectiveScopes = new \WeakMap();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $params = FormParser::parseBody($request);
            $client = $this->authenticator->authenticate($request, $params);

            if (!$this->rateLimiter->allow($client->clientId)) {
                return ResponseFactory::json([
                    'error' => 'invalid_request',
                    'error_description' => 'Too many pushed authorization requests',
                ], 429);
            }

            unset($params['client_secret']);

            if (array_key_exists('request_uri', $params)) {
                throw new InvalidRequestException('request_uri is not allowed in pushed authorization requests');
            }

            if (array_key_exists('client_id', $params) && $params['client_id'] !== $client->clientId) {
                throw new InvalidRequestException('client_id does not match authenticated client');
            }

            $params['client_id'] = $client->clientId;

            $responseType = $params['response_type'] ?? '';

            if ($responseType === '') {
                throw new InvalidRequestException('Missing response_type');
            }

            if ($responseType !== 'code') {
                throw new UnsupportedResponseTypeException('Only response_type=code is supported');
            }

            $redirectUri = $params['redirect_uri'] ?? '';

            if ($redirectUri === '' || !$client->isAllowedRedirectUri($redirectUri)) {
                throw new InvalidRequestException('Invalid redirect_uri');
            }

            $this->validateScopes($client, $params['scope'] ?? null);
            $this->validatePkce($client, $params);
            $this->validateResponseMode($params['response_mode'] ?? null);

            if (array_key_exists('dpop_jkt', $params)) {
                $jkt = $params['dpop_jkt'];

                if (strlen($jkt) !== 43 || strspn($jkt, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-') !== 43) {
                    throw new InvalidRequestException('Invalid dpop_jkt');
                }
            }

            $now = $this->options->now();
            $requestUri = self::REQUEST_URI_PREFIX . TokenGenerator::generate(32);
            $ttl = $this->options->pushedAuthorizationRequestTtl;
            $pushed = new PushedAuthorizationRequest(
                requestUri: $requestUri,
                clientId: $client->clientId,
                parameters: $params,
                expiresAt: $now + $ttl,
                createdAt: $now,
            );

            $this->requests->save($pushed);

            return ResponseFactory::json([
                'request_uri' => $requestUri,
                'expires_in' => $ttl,
            ], 201);
        } catch (OAuth2Exception $exception) {
            return ResponseFactory::oauthError($exception);
        }
    }

    private function validateScopes(Client $client, ?string $rawScope): void
    {
        $allowed = $this->effectiveScopes[$client] ?? null;

        if ($allowed === null) {
            $allowed = $client->scopeSet();

            if ($this->allowedScopes !== null) {
                $allowed = $allowed->intersect($this->allowedScopes);
            }

            $this->effectiveScopes[$client] = $allowed;
        }

        if ($rawScope === null) {
            return;
        }

        try {
            $requested = ScopeSet::fromString($rawScope);
        } catch (InvalidArgumentException) {
            throw new InvalidScopeException('Invalid scope value');
        }

        if (!$requested->isSubsetOf($allowed)) {
            throw new InvalidScopeException('Requested scope exceeds allowed scope');
        }
    }

    /**
     * @param array<string, string> $params
     */
    private function validatePkce(Client $client, array $params): void
    {
        $challenge = $params['code_challenge'] ?? null;
        $method = $params['code_challenge_method'] ?? null;

        if ($challenge !== null) {
            if ($challenge === '') {
                throw new InvalidRequestException('Invalid code_challenge');
            }

            if ($method === null) {
                throw new InvalidRequestException('code_challenge_method is required');
            }

            $resolvedMethod = $method;

            if (!Pkce::isValidMethod($resolvedMethod)) {
                throw new InvalidRequestException('Unsupported code_challenge_method');
            }

            if ($resolvedMethod === Pkce::METHOD_PLAIN && !$this->options->allowPlainPkce) {
                throw new InvalidRequestException('code_challenge_method=plain is not allowed');
            }

            if (!Pkce::isValidChallenge($challenge, $resolvedMethod)) {
                throw new InvalidRequestException('Invalid code_challenge');
            }
        } elseif ($method !== null) {
            throw new InvalidRequestException('code_challenge_method requires code_challenge');
        }

        if ($client->isPublic() && $challenge === null) {
            throw new InvalidRequestException('PKCE code_challenge is required for public clients');
        }
    }

    private function validateResponseMode(?string $responseMode): void
    {
        if ($responseMode === null) {
            return;
        }

        if (!in_array($responseMode, self::SUPPORTED_RESPONSE_MODES, true)) {
            throw new InvalidRequestException('Unsupported response_mode');
        }

        if (str_contains($responseMode, '.jwt') || $responseMode === 'jwt') {
            if ($this->options->authorizationResponseJwtManager === null) {
                throw new InvalidRequestException('JWT response_mode is not configured');
            }
        }
    }
}
