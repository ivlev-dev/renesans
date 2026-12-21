<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Controller\ApiController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\AuthContext;
use Renesans\Http\Message\Response;

final class ApiTokenController extends ApiController
{
    private const int MAX_EXPIRES_IN = 315360000;

    public function __construct(
        private readonly ApiTokenManager $tokens,
    ) {
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->requireInteractiveContext($request);

        if ($context instanceof ResponseInterface) {
            return $context;
        }

        $tokens = [];

        foreach ($this->tokens->listForUser($context->id() ?? '') as $token) {
            $tokens[] = $this->tokenPayload($token);
        }

        return $this->json(['tokens' => $tokens]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->requireInteractiveContext($request);

        if ($context instanceof ResponseInterface) {
            return $context;
        }

        $input = $this->parseInput($request);

        if ($input === null) {
            return $this->error('invalid_json', 400, 'Request body must be a valid JSON object.');
        }

        $errors = [];
        $name = $input['name'] ?? null;

        if (!is_string($name) || trim($name) === '') {
            $errors['name'] = ['Name is required.'];
            $name = '';
        } else {
            $name = trim($name);

            if (strlen($name) > 100) {
                $errors['name'] = ['Name must be at most 100 characters long.'];
            }
        }

        $permissions = [];
        $rawPermissions = $input['permissions'] ?? null;

        if ($rawPermissions !== null) {
            if (!is_array($rawPermissions) || !array_is_list($rawPermissions)) {
                $errors['permissions'] = ['Permissions must be a list of strings.'];
            } else {
                $userPermissions = $context->user()?->getPermissions() ?? [];
                $allowsAll = in_array('*', $userPermissions, true);
                $tokenPermissions = $context->isApiToken() ? ($context->apiTokenPermissions() ?? []) : null;
                $seen = [];

                foreach ($rawPermissions as $permission) {
                    if (!is_string($permission) || trim($permission) === '') {
                        $errors['permissions'][] = 'Permissions must contain only non-empty strings.';
                        continue;
                    }

                    $permission = trim($permission);

                    if (!$allowsAll && !in_array($permission, $userPermissions, true)) {
                        $errors['permissions'][] = sprintf('Permission "%s" is not allowed for this user.', $permission);
                        continue;
                    }

                    if ($tokenPermissions !== null
                        && !in_array('*', $tokenPermissions, true)
                        && !in_array($permission, $tokenPermissions, true)
                    ) {
                        $errors['permissions'][] = sprintf('Permission "%s" is not allowed for the current API token.', $permission);
                        continue;
                    }

                    if (!in_array($permission, $seen, true)) {
                        $seen[] = $permission;
                        $permissions[] = $permission;
                    }
                }
            }
        }

        $expiresIn = $input['expires_in'] ?? null;
        $expiresAt = null;

        if ($expiresIn !== null) {
            if (!is_int($expiresIn) || $expiresIn < 1 || $expiresIn > self::MAX_EXPIRES_IN) {
                $errors['expires_in'] = [sprintf('Expires in must be an integer between 1 and %d seconds.', self::MAX_EXPIRES_IN)];
            } else {
                $expiresAt = $this->tokens->now() + $expiresIn;
            }
        }

        if ($errors !== []) {
            return $this->error('validation_failed', 422, 'The given data was invalid.', $errors);
        }

        $userId = $context->id();

        if ($userId === null || $userId === '') {
            return $this->error('unauthenticated', 401, 'Authentication is required.');
        }

        $issued = $this->tokens->issue($userId, $name, $permissions, $expiresAt);

        return $this->json([
            'token' => $issued->plainToken,
            'api_token' => $this->tokenPayload($issued->token),
        ], 201);
    }

    public function destroy(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->requireInteractiveContext($request);

        if ($context instanceof ResponseInterface) {
            return $context;
        }

        $id = $request->getAttribute('id');

        if (!is_string($id) || $id === '') {
            return $this->error('not_found', 404, 'API token not found.');
        }

        $userId = $context->id() ?? '';
        $owned = false;

        foreach ($this->tokens->listForUser($userId) as $token) {
            if ($token->id === $id) {
                $owned = true;
                break;
            }
        }

        if (!$owned) {
            return $this->error('not_found', 404, 'API token not found.');
        }

        $revoked = $this->tokens->revoke($id);

        if ($revoked === null) {
            return $this->error('not_found', 404, 'API token not found.');
        }

        return new Response(204);
    }

    private function requireInteractiveContext(ServerRequestInterface $request): AuthContext|ResponseInterface
    {
        $context = $this->requireAbility($request, 'api-tokens.manage');

        if ($context instanceof ResponseInterface) {
            return $context;
        }

        if ($context->isApiToken() || $context->guard() !== 'session' || $context->viaRemember()) {
            return $this->error('session_required', 403, 'Managing API tokens requires an interactive session.');
        }

        return $context;
    }
}
