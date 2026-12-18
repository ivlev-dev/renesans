<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\OAuth2\Server\Dpop\DpopException;
use Renesans\OAuth2\Server\Dpop\DpopProofVerifier;
use Renesans\OAuth2\Server\Dpop\DpopReplayStoreInterface;
use Renesans\OAuth2\Server\Dpop\InMemoryDpopReplayStore;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Token\TokenService;

final class UserInfoHandler implements RequestHandlerInterface
{
    private readonly TokenService $tokens;

    private readonly ServerOptions $options;

    private readonly DpopProofVerifier $dpopVerifier;

    public function __construct(
        AccessTokenStoreInterface $accessTokens,
        ServerOptions $oauth2Options,
        private readonly UserInfoProviderInterface $userInfoProvider,
        ?DpopReplayStoreInterface $dpopReplayStore = null,
    ) {
        $this->options = $oauth2Options;
        $this->tokens = new TokenService($accessTokens, new InMemoryRefreshTokenStore(), $oauth2Options);
        $replay = $dpopReplayStore ?? new InMemoryDpopReplayStore(fn (): int => $this->options->now());
        $this->dpopVerifier = new DpopProofVerifier(
            $replay,
            fn (): int => $this->options->now(),
            $this->options->dpopProofLifetime,
        );
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'POST') {
            return $this->error('invalid_request', 'UserInfo endpoint supports GET and POST', 400, null, ['Allow' => 'GET, POST']);
        }

        $headerToken = null;
        $headerScheme = 'Bearer';
        $authorizationHeaders = $request->getHeader('Authorization');

        if (count($authorizationHeaders) > 1) {
            return $this->error('invalid_request', 'Multiple Authorization headers are not allowed');
        }

        if ($authorizationHeaders !== []) {
            $header = trim($authorizationHeaders[0]);

            if ($header !== '') {
                $parsedDpop = $this->parseSchemeToken($header, 'DPoP');

                if ($parsedDpop !== null) {
                    $headerToken = $parsedDpop;
                    $headerScheme = 'DPoP';
                } else {
                    $parsedToken = $this->parseBearer($header);

                    if ($parsedToken === null) {
                        return $this->error('invalid_request', 'Authorization header must use the Bearer or DPoP scheme');
                    }

                    $headerToken = $parsedToken;
                }
            }
        }

        $bodyToken = $method === 'POST' ? $this->bodyAccessToken($request) : null;

        if ($headerToken !== null && $bodyToken !== null) {
            return $this->error('invalid_request', 'Multiple bearer token transport methods are not allowed', 400);
        }

        $rawToken = $headerToken ?? $bodyToken;

        if ($rawToken === null) {
            return $this->error('invalid_request', 'Missing bearer access token');
        }

        $token = $this->tokens->resolveAccessToken($rawToken);

        if ($token === null) {
            return $this->error('invalid_token', 'The access token is invalid');
        }

        $now = $this->tokens->options()->now();

        if (!$token->isUsable($now)) {
            return $this->error('invalid_token', 'The access token is expired or revoked');
        }

        if ($token->isDpopBound() || $headerScheme === 'DPoP') {
            if (!$token->isDpopBound() || $token->dpopJkt === null) {
                return $this->error('invalid_token', 'The access token is not bound to a DPoP key', 401, null, [], 'DPoP');
            }

            if ($headerScheme !== 'DPoP') {
                return $this->error('invalid_token', 'DPoP-bound access token requires the DPoP scheme', 401, null, [], 'DPoP');
            }

            try {
                $proof = $this->dpopVerifier->verifyRequest(
                    request: $request,
                    accessToken: $rawToken,
                    expectedJkt: $token->dpopJkt,
                );
            } catch (DpopException $exception) {
                return $this->error('invalid_dpop_proof', $exception->getErrorDescription(), 401, null, [], 'DPoP');
            }

            if ($proof === null) {
                return $this->error('invalid_dpop_proof', 'DPoP proof header is required', 401, null, [], 'DPoP');
            }
        }

        if (!$token->scopes->contains('openid')) {
            return $this->error(
                'insufficient_scope',
                'The access token does not include the openid scope',
                403,
                'openid',
            );
        }

        if ($token->userId === null) {
            return $this->error('invalid_token', 'The access token is not associated with an end user');
        }

        $subject = $token->subject();
        $claims = $this->userInfoProvider->getClaims($subject, $token->scopes->toArray(), [
            'clientId' => $token->clientId,
        ]);
        $claims['sub'] = $subject;

        try {
            $body = json_encode(
                $claims,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException) {
            return $this->error('server_error', 'Unable to encode user information', 500);
        }

        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ], $body);
    }

    private function parseSchemeToken(string $header, string $scheme): ?string
    {
        $length = strlen($scheme);

        if (strlen($header) < $length + 2 || strncasecmp($header, $scheme, $length) !== 0) {
            return null;
        }

        $offset = strspn($header, " \t\n\r\f\v", $length);

        if ($offset === 0) {
            return null;
        }

        $token = substr($header, $length + $offset);

        if ($token === '' || strpbrk($token, " \t\n\r\f\v") !== false) {
            return null;
        }

        return $token;
    }

    private function parseBearer(string $header): ?string
    {
        if (strlen($header) < 7 || strncasecmp($header, 'Bearer', 6) !== 0) {
            return null;
        }

        $offset = strspn($header, " \t\n\r\f\v", 6);

        if ($offset === 0) {
            return null;
        }

        $token = substr($header, 6 + $offset);

        if ($token === '' || strpbrk($token, " \t\n\r\f\v") !== false) {
            return null;
        }

        return $token;
    }

    private function bodyAccessToken(ServerRequestInterface $request): ?string
    {
        $parsed = $request->getParsedBody();

        if (is_array($parsed)) {
            foreach ($parsed as $key => $value) {
                if ($key === 'access_token' && is_string($value) && $value !== '') {
                    return $value;
                }
            }

            return null;
        }

        $body = (string) $request->getBody();

        if ($body === '') {
            return null;
        }

        $params = [];
        parse_str($body, $params);

        foreach ($params as $key => $value) {
            if ($key === 'access_token' && is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $headers
     */
    private function error(
        string $error,
        string $description,
        int $status = 401,
        ?string $scope = null,
        array $headers = [],
        string $scheme = 'Bearer',
    ): ResponseInterface {
        $challenge = sprintf(
            '%s realm="userinfo", error="%s", error_description="%s"',
            $scheme,
            $error,
            addcslashes($description, '"\\'),
        );

        if ($scope !== null && $scope !== '') {
            $challenge .= sprintf(', scope="%s"', addcslashes($scope, '"\\'));
        }

        $responseHeaders = $headers + [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
            'WWW-Authenticate' => $challenge,
        ];

        return new Response($status, $responseHeaders, json_encode([
            'error' => $error,
            'error_description' => $description,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
