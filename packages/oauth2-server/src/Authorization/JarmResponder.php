<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Authorization;

use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\ServerErrorException;
use Renesans\OAuth2\Server\ServerOptions;

final class JarmResponder
{
    public const JWT_QUERY = 'query.jwt';

    public const JWT_FRAGMENT = 'fragment.jwt';

    public const JWT_FORM_POST = 'form_post.jwt';

    public const JWT = 'jwt';

    public function __construct(
        private readonly ServerOptions $options,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function respond(
        string $redirectUri,
        string $responseMode,
        array $params,
        string $clientId,
        ?string $responseType = null,
    ): AuthorizationResponse {
        $mode = $responseMode === '' ? 'query' : $responseMode;

        if (!in_array($mode, [
            'query',
            'fragment',
            'form_post',
            self::JWT_QUERY,
            self::JWT_FRAGMENT,
            self::JWT_FORM_POST,
            self::JWT,
        ], true)) {
            throw new InvalidRequestException('Unsupported response_mode');
        }

        if (!str_ends_with($mode, '.jwt') && $mode !== self::JWT) {
            return AuthorizationResponse::fromParams($redirectUri, $params, $mode);
        }

        $jwt = $this->sign($params, $clientId);
        $delivery = $mode === self::JWT
            ? match ($responseType) {
                'code', null, '' => self::JWT_QUERY,
                default => self::JWT_FRAGMENT,
            }
        : $mode;

        return match ($delivery) {
            self::JWT_QUERY => new AuthorizationResponse(
                \Renesans\OAuth2\Server\Support\UriHelper::appendQuery($redirectUri, ['response' => $jwt]),
            ),
            self::JWT_FRAGMENT => AuthorizationResponse::fromParams($redirectUri, ['response' => $jwt], 'fragment'),
            self::JWT_FORM_POST => AuthorizationResponse::htmlFormPost($redirectUri, ['response' => $jwt]),
            default => throw new InvalidRequestException('Unsupported response_mode'),
        };
    }

    public function supportsJwtMode(string $responseMode): bool
    {
        return $responseMode === self::JWT
            || $responseMode === self::JWT_QUERY
            || $responseMode === self::JWT_FRAGMENT
            || $responseMode === self::JWT_FORM_POST;
    }

    /**
     * @param array<string, string> $params
     */
    private function sign(array $params, string $clientId): string
    {
        if (array_key_exists('code', $params) && array_key_exists('error', $params)) {
            throw new InvalidRequestException('Authorization response must not contain both code and error');
        }

        $manager = $this->options->authorizationResponseJwtManager;

        if ($manager === null) {
            throw new InvalidRequestException('JWT authorization responses are not configured');
        }

        $issuer = $this->options->issuer;

        if ($issuer === null || $issuer === '') {
            throw new ServerErrorException('Issuer is required for signed authorization responses');
        }

        $now = $this->options->now();
        $claims = [
            'iss' => $issuer,
            'aud' => $clientId,
            'iat' => $now,
            'exp' => $now + $this->options->authorizationResponseTtl,
        ];

        foreach ($params as $name => $value) {
            if ($value !== '') {
                $claims[$name] = $value;
            }
        }

        return $manager->issue(
            $claims,
            algorithm: $this->options->authorizationResponseSigningAlgorithm,
            typ: 'oauth-authz-resp+jwt',
        );
    }
}
