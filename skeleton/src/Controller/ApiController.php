<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use DateTimeImmutable;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\ApiToken;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\AuthContext;
use Renesans\Auth\AuthMiddleware;
use Renesans\Auth\UserInterface;
use Renesans\Http\Message\Response;
use Throwable;

abstract class ApiController
{
    /**
     * @param array<string, mixed> $data
     */
    protected function json(array $data, int $status = 200): ResponseInterface
    {
        $payload = json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], $payload);
    }

    /**
     * @param array<string, mixed>|null $details
     */
    protected function error(string $error, int $status, ?string $message = null, ?array $details = null): ResponseInterface
    {
        $payload = ['error' => $error];

        if ($message !== null && $message !== '') {
            $payload['message'] = $message;
        }

        if ($details !== null && $details !== []) {
            $payload['details'] = $details;
        }

        return $this->json($payload, $status);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function parseInput(ServerRequestInterface $request): ?array
    {
        $stream = $request->getBody();

        if ($stream->isSeekable()) {
            try {
                $stream->rewind();
            } catch (Throwable) {
            }
        }

        $raw = (string) $stream;
        $header = $request->getHeaderLine('Content-Type');
        $semicolon = strpos($header, ';');
        $contentType = strtolower(trim($semicolon === false ? $header : substr($header, 0, $semicolon)));

        if ($contentType === 'application/json' || str_ends_with($contentType, '+json')) {
            return $this->decodeJsonObject($raw);
        }

        if ($contentType === 'application/x-www-form-urlencoded') {
            if (trim($raw) === '') {
                return [];
            }

            $params = [];
            parse_str($raw, $params);

            return $this->normalizeStringKeys($params);
        }

        if (trim($raw) !== '') {
            $decoded = $this->decodeJsonObject($raw);

            if ($decoded !== null) {
                return $decoded;
            }
        }

        $parsed = $request->getParsedBody();

        return is_array($parsed) ? $this->normalizeStringKeys($parsed) : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJsonObject(string $raw): ?array
    {
        if (trim($raw) === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            return null;
        }

        return $this->normalizeStringKeys($decoded);
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>
     */
    private function normalizeStringKeys(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                continue;
            }

            $result[$key] = $value;
        }

        return $result;
    }

    protected function context(ServerRequestInterface $request): ?AuthContext
    {
        return AuthMiddleware::contextFromRequest($request);
    }

    protected function authenticated(ServerRequestInterface $request): ?AuthContext
    {
        $context = $this->context($request);

        return $context !== null && $context->isAuthenticated() ? $context : null;
    }

    protected function requireAuthenticated(ServerRequestInterface $request): AuthContext|ResponseInterface
    {
        $context = $this->authenticated($request);

        if ($context === null) {
            return $this->error('unauthenticated', 401, 'Authentication is required.');
        }

        return $context;
    }

    protected function requireAbility(ServerRequestInterface $request, string $ability): AuthContext|ResponseInterface
    {
        $context = $this->requireAuthenticated($request);

        if ($context instanceof ResponseInterface) {
            return $context;
        }

        if (!$context->can($ability)) {
            return $this->error('forbidden', 403, 'This action is unauthorized.');
        }

        return $context;
    }

    protected function requireUser(ServerRequestInterface $request): UserInterface|ResponseInterface
    {
        $context = $this->requireAuthenticated($request);

        if ($context instanceof ResponseInterface) {
            return $context;
        }

        $user = $context->user();

        if ($user === null) {
            return $this->error('unauthenticated', 401, 'Authentication is required.');
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    protected function userPayload(UserInterface $user): array
    {
        if ($user instanceof User) {
            return [
                'id' => $user->getId(),
                'name' => $user->getName(),
                'email' => $user->getEmail(),
                'roles' => $user->getRoles(),
                'permissions' => $user->getPermissions(),
                'email_verified' => $user->getEmailVerifiedAt() !== null,
                'email_verified_at' => $this->formatTimestamp($user->getEmailVerifiedAt()?->getTimestamp()),
                'created_at' => $this->formatTimestamp($user->getCreatedAt()?->getTimestamp()),
            ];
        }

        return [
            'id' => $user->getAuthIdentifier(),
            'roles' => $user->getRoles(),
            'permissions' => $user->getPermissions(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function tokenPayload(ApiToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'permissions' => $token->permissions,
            'expires_at' => $this->formatTimestamp($token->expiresAt),
            'last_used_at' => $this->formatTimestamp($token->lastUsedAt),
            'revoked_at' => $this->formatTimestamp($token->revokedAt),
            'created_at' => $this->formatTimestamp($token->createdAt),
            'fingerprint' => $token->fingerprint,
        ];
    }

    protected function formatTimestamp(?int $timestamp): ?string
    {
        if ($timestamp === null) {
            return null;
        }

        return (new DateTimeImmutable('@' . $timestamp))->format(DATE_ATOM);
    }

    protected function extractApiToken(ServerRequestInterface $request): ?string
    {
        $authorization = trim($request->getHeaderLine('Authorization'));

        if ($authorization !== '' && preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches) === 1) {
            $token = trim($matches[1]);

            if ($token !== '') {
                return $token;
            }
        }

        $apiKey = trim($request->getHeaderLine('X-API-Key'));

        return $apiKey !== '' ? $apiKey : null;
    }

    protected function currentApiToken(ServerRequestInterface $request, ApiTokenManager $manager): ?ApiToken
    {
        $plain = $this->extractApiToken($request);

        if ($plain === null) {
            return null;
        }

        return $manager->find($plain);
    }

}
