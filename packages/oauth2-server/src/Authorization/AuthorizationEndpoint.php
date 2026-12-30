<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Authorization;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\OAuth2\Server\Dpop\DpopKeyThumbprint;
use Renesans\OAuth2\Server\Dpop\DpopReplayStoreInterface;
use Renesans\OAuth2\Server\Endpoint\PushedAuthorizationEndpoint;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\InvalidScopeException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\Exception\UnsupportedResponseTypeException;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\Pkce;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\AuthorizationCodeStoreInterface;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;
use Renesans\OAuth2\Server\Store\PushedAuthorizationRequestStoreInterface;
use Renesans\OAuth2\Server\Support\FormParser;
use Renesans\OAuth2\Server\Support\ResponseFactory;

final class AuthorizationEndpoint implements RequestHandlerInterface
{
    private readonly AuthorizationRequestHandlerInterface|Closure $handler;

    private readonly ?ScopeSet $allowedScopes;

    /**
     * @var \WeakMap<Client, ScopeSet>
     */
    private readonly \WeakMap $effectiveScopes;

    /**
     * @param AuthorizationRequestHandlerInterface|callable(AuthorizationRequest): AuthorizationResponse $handler
     */
    public function __construct(
        private readonly ClientStoreInterface $clients,
        private readonly ServerOptions $options,
        AuthorizationRequestHandlerInterface|callable $handler,
        private readonly ?PushedAuthorizationRequestStoreInterface $parStore = null,
        private readonly ?DpopReplayStoreInterface $replayStore = null,
    ) {
        $this->handler = $handler instanceof AuthorizationRequestHandlerInterface
            ? $handler
            : Closure::fromCallable($handler);
        $this->allowedScopes = $this->options->allowedScopes !== null
            ? ScopeSet::fromArray($this->options->allowedScopes)
            : null;
        $this->effectiveScopes = new \WeakMap();
    }

    /**
     * @param AuthorizationDecisionInterface|callable(AuthorizationRequest): AuthorizationRequestResult $decision
     */
    public static function withDecision(
        ClientStoreInterface $clients,
        AuthorizationCodeStoreInterface $codes,
        ServerOptions $options,
        AuthorizationDecisionInterface|callable $decision,
        ?PushedAuthorizationRequestStoreInterface $parStore = null,
        ?DpopReplayStoreInterface $replayStore = null,
    ): self {
        $service = new AuthorizationService($codes, $options);

        return new self(
            $clients,
            $options,
            new DecisionAuthorizationHandler($decision, $service),
            $parStore,
            $replayStore,
        );
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $state = null;
        $redirectUri = null;
        $client = null;
        $responseMode = null;

        try {
            if (strtoupper($request->getMethod()) !== 'GET') {
                throw new InvalidRequestException('Authorization endpoint requires HTTP GET');
            }

            $rawParams = FormParser::parseQuery($request);
            $params = $rawParams;
            $usedRequestUri = array_key_exists('request_uri', $rawParams);

            if ($usedRequestUri && array_key_exists('request', $rawParams)) {
                throw new InvalidRequestException('request and request_uri parameters cannot be combined');
            }

            if ($usedRequestUri) {
                $params = $this->resolvePushedAuthorizationRequest($rawParams, $request);
            } elseif (array_key_exists('request', $rawParams)) {
                $params = $this->resolveRequestObject($rawParams, $request);
            }

            $clientId = $params['client_id'] ?? '';
            if ($clientId === '') {
                throw new InvalidRequestException('Missing client_id');
            }

            $client = $this->clients->find($clientId);
            if ($client === null) {
                throw new InvalidRequestException('Unknown client');
            }

            if (
                ($this->options->requirePushedAuthorizationRequests || $client->requiresPushedAuthorizationRequests())
                && !$usedRequestUri
            ) {
                throw new InvalidRequestException('Pushed authorization request is required');
            }

            $redirectUri = $params['redirect_uri'] ?? '';
            if ($redirectUri === '' || !$client->isAllowedRedirectUri($redirectUri)) {
                throw new InvalidRequestException('Invalid redirect_uri');
            }

            if (array_key_exists('state', $params)) {
                $state = $params['state'];
            }
        } catch (OAuth2Exception $exception) {
            return ResponseFactory::oauthError($exception);
        }

        try {
            $responseMode = $this->resolveResponseMode($params);
            $responseType = $params['response_type'] ?? '';

            if ($responseType === '') {
                throw new InvalidRequestException('Missing response_type');
            }

            if ($responseType !== 'code') {
                throw new UnsupportedResponseTypeException('Only response_type=code is supported');
            }

            $scopes = $this->resolveScopes($client, array_key_exists('scope', $params) ? $params['scope'] : null);

            $challenge = array_key_exists('code_challenge', $params) ? $params['code_challenge'] : null;
            $methodParam = array_key_exists('code_challenge_method', $params) ? $params['code_challenge_method'] : null;
            $method = null;

            if ($challenge !== null) {
                if ($challenge === '') {
                    throw new InvalidRequestException('Invalid code_challenge');
                }

                if ($methodParam === null) {
                    throw new InvalidRequestException('code_challenge_method is required');
                }

                $method = $methodParam;

                if (!Pkce::isValidMethod($method)) {
                    throw new InvalidRequestException('Unsupported code_challenge_method');
                }

                if ($method === Pkce::METHOD_PLAIN && !$this->options->allowPlainPkce) {
                    throw new InvalidRequestException('code_challenge_method=plain is not allowed');
                }

                if (!Pkce::isValidChallenge($challenge, $method)) {
                    throw new InvalidRequestException('Invalid code_challenge');
                }
            } elseif ($methodParam !== null) {
                throw new InvalidRequestException('code_challenge_method requires code_challenge');
            }

            if ($client->isPublic() && $challenge === null) {
                throw new InvalidRequestException('PKCE code_challenge is required for public clients');
            }

            $dpopJkt = array_key_exists('dpop_jkt', $params) ? $params['dpop_jkt'] : null;
            if ($dpopJkt !== null && ($dpopJkt === '' || !DpopKeyThumbprint::isValid($dpopJkt))) {
                throw new InvalidRequestException('Invalid dpop_jkt');
            }

            $nonce = array_key_exists('nonce', $params) ? $params['nonce'] : null;
            $nonce = $nonce === '' ? null : $nonce;
            $prompt = array_key_exists('prompt', $params) ? $params['prompt'] : null;
            $prompt = $prompt === '' ? null : $prompt;

            $authorizationRequest = new AuthorizationRequest(
                client: $client,
                redirectUri: $redirectUri,
                responseType: $responseType,
                scopes: $scopes,
                state: $state,
                codeChallenge: $challenge,
                codeChallengeMethod: $method,
                nonce: $nonce,
                prompt: $prompt,
                responseMode: $responseMode,
                dpopJkt: $dpopJkt,
            );

            $response = $this->handler instanceof AuthorizationRequestHandlerInterface
                ? $this->handler->handle($authorizationRequest)
                : ($this->handler)($authorizationRequest);

            return $this->toResponse($response);
        } catch (OAuth2Exception $exception) {
            return $this->errorResponse($redirectUri, $client, $responseMode, $exception, $state, $params['response_type'] ?? null);
        }
    }

    /**
     * @param array<string, string> $rawParams
     * @return array<string, string>
     */
    private function resolvePushedAuthorizationRequest(array $rawParams, ServerRequestInterface $request): array
    {
        if ($this->parStore === null) {
            throw new InvalidRequestException('request_uri is not supported');
        }

        $extra = array_diff_key($rawParams, ['client_id' => true, 'request_uri' => true]);

        if ($extra !== []) {
            throw new InvalidRequestException('Additional parameters cannot be combined with request_uri');
        }

        $clientId = $rawParams['client_id'] ?? '';
        if ($clientId === '') {
            throw new InvalidRequestException('Missing client_id');
        }

        $requestUri = $rawParams['request_uri'] ?? '';
        if ($requestUri === '' || !str_starts_with($requestUri, PushedAuthorizationEndpoint::REQUEST_URI_PREFIX)) {
            throw new InvalidRequestException('Invalid request_uri');
        }

        $found = $this->parStore->find($requestUri);

        if ($found === null) {
            throw new InvalidRequestException('Invalid or expired request_uri');
        }

        if (!hash_equals($found->clientId, $clientId)) {
            throw new InvalidRequestException('client_id does not match request_uri');
        }

        $pushed = $this->parStore->consume($requestUri);

        if ($pushed === null) {
            throw new InvalidRequestException('Invalid or expired request_uri');
        }

        $params = $pushed->parameters;
        $params['client_id'] = $pushed->clientId;

        return $params;
    }

    /**
     * @param array<string, string> $rawParams
     * @return array<string, string>
     */
    private function resolveRequestObject(array $rawParams, ServerRequestInterface $request): array
    {
        $extra = array_diff_key($rawParams, ['client_id' => true, 'request' => true]);

        if ($extra !== []) {
            throw new InvalidRequestException('Additional parameters cannot be combined with request');
        }

        $clientId = $rawParams['client_id'] ?? '';
        if ($clientId === '') {
            throw new InvalidRequestException('Missing client_id');
        }

        $client = $this->clients->find($clientId);
        if ($client === null) {
            throw new InvalidRequestException('Unknown client');
        }

        $requestObject = $rawParams['request'] ?? '';
        if ($requestObject === '') {
            throw new InvalidRequestException('Invalid request object');
        }

        $authorizationEndpoint = (string) $request->getUri();
        $question = strpos($authorizationEndpoint, '?');
        if ($question !== false) {
            $authorizationEndpoint = substr($authorizationEndpoint, 0, $question);
        }

        $params = RequestObjectValidator::validate(
            requestObject: $requestObject,
            client: $client,
            issuer: $this->options->issuer,
            authorizationEndpoint: $authorizationEndpoint,
            now: $this->options->now(),
            leeway: $this->options->requestObjectLeeway,
            replayStore: $this->replayStore,
            lifetime: $this->options->requestObjectLifetime,
        );

        $params['client_id'] = $client->clientId;

        return $params;
    }

    /**
     * @param array<string, string> $params
     */
    private function resolveResponseMode(array $params): string
    {
        $mode = $params['response_mode'] ?? '';

        if ($mode === '') {
            return 'query';
        }

        if (!in_array($mode, PushedAuthorizationEndpoint::SUPPORTED_RESPONSE_MODES, true)) {
            throw new InvalidRequestException('Unsupported response_mode');
        }

        if ((str_ends_with($mode, '.jwt') || $mode === 'jwt') && $this->options->authorizationResponseJwtManager === null) {
            throw new InvalidRequestException('response_mode is not supported');
        }

        return $mode;
    }

    private function toResponse(AuthorizationResponse $response): ResponseInterface
    {
        if ($response->htmlBody !== null) {
            return new Response(
                $response->status,
                $response->headers + [
                    'Cache-Control' => 'no-store',
                    'Pragma' => 'no-cache',
                ],
                $response->htmlBody,
            );
        }

        return ResponseFactory::redirect($response->location, $response->status, $response->headers);
    }

    private function errorResponse(
        string $redirectUri,
        Client $client,
        ?string $responseMode,
        OAuth2Exception $exception,
        ?string $state,
        ?string $responseType = null,
    ): ResponseInterface {
        $mode = $responseMode ?? 'query';

        try {
            if ($mode === 'query') {
                return ResponseFactory::redirect(
                    AuthorizationResponse::error(
                        $redirectUri,
                        $exception->getError(),
                        $exception->getErrorDescription(),
                        $state,
                    )->location,
                );
            }

            $params = ['error' => $exception->getError()];

            if ($exception->getErrorDescription() !== '') {
                $params['error_description'] = $exception->getErrorDescription();
            }

            if ($state !== null) {
                $params['state'] = $state;
            }

            $response = (new JarmResponder($this->options))->respond(
                $redirectUri,
                $mode,
                $params,
                $client->clientId,
                $responseType,
            );

            return $this->toResponse($response);
        } catch (OAuth2Exception) {
            return ResponseFactory::redirect(
                AuthorizationResponse::error(
                    $redirectUri,
                    $exception->getError(),
                    $exception->getErrorDescription(),
                    $state,
                )->location,
            );
        }
    }

    private function resolveScopes(Client $client, ?string $rawScope): ScopeSet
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
            if ($this->options->defaultScopes === []) {
                return new ScopeSet();
            }

            return ScopeSet::fromArray($this->options->defaultScopes)->intersect($allowed);
        }

        try {
            $requested = ScopeSet::fromString($rawScope);
        } catch (\InvalidArgumentException) {
            throw new InvalidScopeException('Invalid scope value');
        }

        if (!$requested->isSubsetOf($allowed)) {
            throw new InvalidScopeException('Requested scope exceeds allowed scope');
        }

        return $requested;
    }
}
