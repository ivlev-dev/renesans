<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\OAuth2\Server\AccessTokenContext;
use Renesans\OAuth2\Server\Dpop\DpopException;
use Renesans\OAuth2\Server\Dpop\DpopProofVerifier;
use Renesans\OAuth2\Server\Dpop\DpopReplayStoreInterface;
use Renesans\OAuth2\Server\Dpop\InMemoryDpopReplayStore;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Support\ResponseFactory;
use Renesans\OAuth2\Server\Token\TokenService;

class DpopTokenMiddleware implements MiddlewareInterface
{
    private const WHITESPACE = " \t\n\r\f\v";

    private readonly ServerOptions $options;

    private readonly TokenService $tokens;

    private readonly ScopeSet $requiredScopes;

    private readonly DpopProofVerifier $verifier;

    /**
     * @param ScopeSet|list<string> $requiredScopes
     */
    public function __construct(
        AccessTokenStoreInterface $accessTokens,
        ?ServerOptions $options = null,
        ScopeSet|array $requiredScopes = [],
        ?DpopReplayStoreInterface $replayStore = null,
    ) {
        $this->options = $options ?? new ServerOptions();
        $this->tokens = new TokenService($accessTokens, new InMemoryRefreshTokenStore(), $this->options);
        $required = $requiredScopes instanceof ScopeSet ? $requiredScopes : ScopeSet::fromArray($requiredScopes);

        if ($required->isEmpty() && $this->options->requiredScopes !== []) {
            $required = ScopeSet::fromArray($this->options->requiredScopes);
        }

        $this->requiredScopes = $required;
        $replay = $replayStore ?? new InMemoryDpopReplayStore(fn (): int => $this->options->now());
        $this->verifier = new DpopProofVerifier(
            $replay,
            fn (): int => $this->options->now(),
            $this->options->dpopProofLifetime,
        );
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $authorizationHeaders = $request->getHeader('Authorization');

        if ($authorizationHeaders === []) {
            return $this->error('invalid_request', 'Missing Authorization header', 401);
        }

        if (count($authorizationHeaders) > 1) {
            return $this->error('invalid_request', 'Multiple Authorization headers are not allowed', 401);
        }

        $header = trim($authorizationHeaders[0]);

        if ($header === '') {
            return $this->error('invalid_request', 'Missing Authorization header', 401);
        }

        if (strlen($header) < 5 || strncasecmp($header, 'DPoP', 4) !== 0) {
            return $this->error('invalid_request', 'Authorization header must use the DPoP scheme', 401);
        }

        $offset = strspn($header, self::WHITESPACE, 4);

        if ($offset === 0) {
            return $this->error('invalid_request', 'Authorization header must use the DPoP scheme', 401);
        }

        $rawToken = substr($header, 4 + $offset);

        if ($rawToken === '' || strpbrk($rawToken, self::WHITESPACE) !== false) {
            return $this->error('invalid_request', 'Authorization header must use the DPoP scheme', 401);
        }

        $token = $this->tokens->resolveAccessToken($rawToken);

        if ($token === null) {
            return $this->error('invalid_token', 'The access token is invalid', 401);
        }

        if (!$token->isUsable($this->options->now())) {
            return $this->error('invalid_token', 'The access token is expired or revoked', 401);
        }

        if (!$token->isDpopBound() || $token->dpopJkt === null) {
            return $this->error('invalid_token', 'The access token is not bound to a DPoP key', 401);
        }

        try {
            $proof = $this->verifier->verifyRequest(
                request: $request,
                accessToken: $rawToken,
                expectedJkt: $token->dpopJkt,
            );
        } catch (DpopException $exception) {
            return $this->error('invalid_dpop_proof', $exception->getErrorDescription(), 401);
        }

        if ($proof === null) {
            return $this->error('invalid_dpop_proof', 'DPoP proof header is required', 401);
        }

        if (!$this->requiredScopes->isEmpty() && !$this->requiredScopes->isSubsetOf($token->scopes)) {
            return $this->error(
                'insufficient_scope',
                'The access token does not have the required scope',
                403,
                $this->requiredScopes->toString(),
            );
        }

        $context = new AccessTokenContext(
            token: $token,
            scopes: $token->scopes,
            userId: $token->userId,
            clientId: $token->clientId,
        );

        $attributes = [
            AccessToken::class => $token,
            AccessTokenContext::class => $context,
            'oauth2.token' => $token,
            'oauth2.context' => $context,
            'oauth2.dpop_jkt' => $proof->jkt,
        ];

        if ($request instanceof ServerRequest) {
            $request = $request->withAddedAttributes($attributes);
        } else {
            foreach ($attributes as $name => $value) {
                $request = $request->withAttribute($name, $value);
            }
        }

        return $handler->handle($request);
    }

    private function error(string $error, string $description, int $status, ?string $scope = null): ResponseInterface
    {
        $challenge = sprintf(
            'DPoP realm="api", error="%s", error_description="%s"',
            $error,
            addcslashes($description, '"\\'),
        );

        if ($scope !== null && $scope !== '') {
            $challenge .= sprintf(', scope="%s"', addcslashes($scope, '"\\'));
        }

        return ResponseFactory::json(
            ['error' => $error, 'error_description' => $description],
            $status,
            ['WWW-Authenticate' => $challenge],
        );
    }
}
