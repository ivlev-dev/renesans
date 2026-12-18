<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\OAuth2\Server\AccessTokenContext;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Support\ResponseFactory;
use Renesans\OAuth2\Server\Token\TokenService;

class BearerTokenMiddleware implements MiddlewareInterface
{
    private const WHITESPACE = " \t\n\r\f\v";

    private readonly ServerOptions $options;

    private readonly TokenService $tokens;

    private readonly ScopeSet $requiredScopes;

    /**
     * @param ScopeSet|list<string> $requiredScopes
     */
    public function __construct(
        AccessTokenStoreInterface $accessTokens,
        ?ServerOptions $options = null,
        ScopeSet|array $requiredScopes = [],
    ) {
        $this->options = $options ?? new ServerOptions();
        $this->tokens = new TokenService($accessTokens, new InMemoryRefreshTokenStore(), $this->options);
        $required = $requiredScopes instanceof ScopeSet ? $requiredScopes : ScopeSet::fromArray($requiredScopes);

        if ($required->isEmpty() && $this->options->requiredScopes !== []) {
            $required = ScopeSet::fromArray($this->options->requiredScopes);
        }

        $this->requiredScopes = $required;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $authorizationHeaders = $request->getHeader('Authorization');

        if ($authorizationHeaders === []) {
            return $this->error('invalid_request', 'Missing Authorization header', 401);
        }

        $rawToken = null;

        foreach ($authorizationHeaders as $header) {
            $trimmed = trim($header);

            if ($trimmed === '') {
                continue;
            }

            if (strlen($trimmed) < 7 || strncasecmp($trimmed, 'Bearer', 6) !== 0) {
                return $this->error('invalid_request', 'Authorization header must use the Bearer scheme', 401);
            }

            $offset = strspn($trimmed, self::WHITESPACE, 6);

            if ($offset === 0) {
                return $this->error('invalid_request', 'Authorization header must use the Bearer scheme', 401);
            }

            $token = substr($trimmed, 6 + $offset);

            if ($token === '' || strpbrk($token, self::WHITESPACE) !== false) {
                return $this->error('invalid_request', 'Authorization header must use the Bearer scheme', 401);
            }

            if ($rawToken !== null) {
                return $this->error('invalid_request', 'Exactly one bearer token must be provided', 401);
            }

            $rawToken = $token;
        }

        if ($rawToken === null) {
            return $this->error('invalid_request', 'Exactly one bearer token must be provided', 401);
        }

        $token = $this->tokens->resolveAccessToken($rawToken);

        if ($token === null) {
            return $this->error('invalid_token', 'The access token is invalid', 401);
        }

        if (!$token->isUsable($this->options->now())) {
            return $this->error('invalid_token', 'The access token is expired or revoked', 401);
        }

        if ($token->isDpopBound()) {
            return $this->error('invalid_token', 'DPoP-bound access token requires the DPoP scheme', 401);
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
            'Bearer realm="api", error="%s", error_description="%s"',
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
