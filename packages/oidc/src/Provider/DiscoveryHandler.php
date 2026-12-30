<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\OAuth2\Server\ServerOptions;

final class DiscoveryHandler implements RequestHandlerInterface
{
    private ?string $encodedMetadata = null;

    public function __construct(
        private readonly OidcProviderOptions $options,
        private readonly ?ServerOptions $oauth2Options = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        $serverAllowPlainPkce = $this->oauth2Options !== null && $this->oauth2Options->allowPlainPkce;
        $serverJarm = $this->oauth2Options !== null && $this->oauth2Options->authorizationResponseJwtManager !== null;
        $serverRequirePar = $this->oauth2Options !== null && $this->oauth2Options->requirePushedAuthorizationRequests;
        $allowPlainPkce = $this->options->allowPlainPkce || $serverAllowPlainPkce;
        $jarm = $this->options->authorizationResponseJwtManager !== null || $serverJarm;
        $responseModes = ['query', 'fragment', 'form_post'];

        if ($jarm) {
            $responseModes = ['query', 'fragment', 'form_post', 'query.jwt', 'fragment.jwt', 'form_post.jwt', 'jwt'];
        }

        $metadata = [
            'issuer' => $this->options->issuer,
            'authorization_endpoint' => $this->options->authorizationEndpoint,
            'token_endpoint' => $this->options->tokenEndpoint,
            'userinfo_endpoint' => $this->options->userInfoEndpoint,
            'jwks_uri' => $this->options->jwksUri,
            'revocation_endpoint' => $this->options->revocationEndpoint,
            'introspection_endpoint' => $this->options->introspectionEndpoint,
            'end_session_endpoint' => $this->options->endSessionEndpoint,
            'pushed_authorization_request_endpoint' => $this->options->pushedAuthorizationEndpoint,
            'device_authorization_endpoint' => $this->options->deviceAuthorizationEndpoint,
            'device_verification_endpoint' => $this->options->deviceVerificationEndpoint,
            'response_types_supported' => ['code'],
            'response_modes_supported' => $responseModes,
            'grant_types_supported' => [
                'authorization_code',
                'refresh_token',
                'client_credentials',
                'urn:ietf:params:oauth:grant-type:device_code',
            ],
            'subject_types_supported' => [$this->options->subjectType],
            'id_token_signing_alg_values_supported' => [$this->options->signingAlgorithm],
            'dpop_signing_alg_values_supported' => ['ES256', 'ES384', 'ES512', 'RS256', 'RS384', 'RS512', 'EdDSA'],
            'request_parameter_supported' => $this->options->requestParameterSupported,
            'request_uri_parameter_supported' => $this->options->requestUriParameterSupported,
            'require_pushed_authorization_requests' => $this->options->requirePushedAuthorizationRequests || $serverRequirePar,
            'scopes_supported' => $this->options->allowedScopes,
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'code_challenge_methods_supported' => $allowPlainPkce ? ['S256', 'plain'] : ['S256'],
            'claims_supported' => $this->options->claimsSupported,
        ];

        if ($jarm) {
            $metadata['authorization_signing_alg_values_supported'] = [$this->options->signingAlgorithm];
        }

        return $metadata;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (strcasecmp($request->getMethod(), 'GET') !== 0) {
            return $this->error('method_not_allowed', 'Discovery endpoint requires HTTP GET', 405, ['Allow' => 'GET']);
        }

        if ($this->encodedMetadata === null) {
            try {
                $this->encodedMetadata = json_encode(
                    $this->metadata(),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                );
            } catch (JsonException) {
                return $this->error('server_error', 'Unable to encode discovery metadata', 500);
            }
        }

        $body = $this->encodedMetadata;

        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => $this->options->discoveryCacheControl,
        ], $body);
    }

    /**
     * @param array<string, string> $headers
     */
    private function error(string $error, string $description, int $status, array $headers = []): ResponseInterface
    {
        $headers += [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ];

        return new Response($status, $headers, json_encode([
            'error' => $error,
            'error_description' => $description,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
