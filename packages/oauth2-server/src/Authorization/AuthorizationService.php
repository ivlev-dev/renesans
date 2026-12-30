<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Authorization;

use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\InvalidScopeException;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\AuthorizationCodeStoreInterface;

final class AuthorizationService
{
    public function __construct(
        private readonly AuthorizationCodeStoreInterface $codes,
        private readonly ServerOptions $options = new ServerOptions(),
    ) {
    }

    public function approve(
        AuthorizationRequest $request,
        string $userId,
        ?ScopeSet $scopes = null,
        ?int $authTime = null,
    ): AuthorizationResponse {
        if ($userId === '') {
            throw new InvalidRequestException('Approved authorization requires a userId');
        }

        $approvedScopes = $scopes ?? $request->scopes;

        if (!$approvedScopes->isSubsetOf($request->scopes)) {
            throw new InvalidScopeException('Approved scopes exceed the requested scopes');
        }

        $now = $this->options->now();
        $rawCode = TokenGenerator::generateCode();

        $code = new AuthorizationCode(
            codeHash: TokenGenerator::hash($rawCode),
            clientId: $request->client->clientId,
            userId: $userId,
            redirectUri: $request->redirectUri,
            scopes: $approvedScopes,
            expiresAt: $now + $this->options->authorizationCodeTtl,
            codeChallenge: $request->codeChallenge,
            codeChallengeMethod: $request->codeChallengeMethod,
            nonce: $request->nonce,
            authTime: $authTime ?? $now,
            createdAt: $now,
            dpopJkt: $request->dpopJkt,
        );

        $this->codes->save($code);

        $params = ['code' => $rawCode];

        if ($request->state !== null) {
            $params['state'] = $request->state;
        }

        $mode = $request->resolvedResponseMode();

        if ($mode === 'query') {
            return AuthorizationResponse::success($request->redirectUri, $rawCode, $request->state);
        }

        return (new JarmResponder($this->options))->respond(
            $request->redirectUri,
            $mode,
            $params,
            $request->client->clientId,
            $request->responseType,
        );
    }

    public function deny(
        AuthorizationRequest $request,
        string $error = 'access_denied',
        string $errorDescription = '',
    ): AuthorizationResponse {
        $resolvedError = $error === '' ? 'access_denied' : $error;
        $mode = $request->resolvedResponseMode();

        if ($mode === 'query') {
            return AuthorizationResponse::error(
                $request->redirectUri,
                $resolvedError,
                $errorDescription,
                $request->state,
            );
        }

        $params = ['error' => $resolvedError];

        if ($errorDescription !== '') {
            $params['error_description'] = $errorDescription;
        }

        if ($request->state !== null) {
            $params['state'] = $request->state;
        }

        return (new JarmResponder($this->options))->respond(
            $request->redirectUri,
            $mode,
            $params,
            $request->client->clientId,
            $request->responseType,
        );
    }
}
