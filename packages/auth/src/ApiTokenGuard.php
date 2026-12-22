<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\Contracts\UserInterface;

final class ApiTokenGuard implements GuardInterface
{
    public function __construct(
        private readonly ApiTokenManager $manager,
        private readonly UserProviderInterface $provider,
        private readonly bool $allowBearer = true,
        private readonly bool $allowApiKey = true,
        private readonly string $apiKeyHeader = 'X-API-Key',
    ) {
        if ($this->apiKeyHeader === '' || preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D', $this->apiKeyHeader) !== 1) {
            throw new InvalidArgumentException('API key header name is invalid.');
        }
    }

    public function authenticate(ServerRequestInterface $request): ?UserInterface
    {
        return $this->authenticateResult($request)?->user;
    }

    public function authenticateResult(ServerRequestInterface $request): ?ApiTokenAuthenticationResult
    {
        foreach ($this->tokensFromRequest($request) as $token) {
            $result = $this->authenticateTokenResult($token);

            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    public function authenticateToken(string $plainToken, ?int $now = null): ?UserInterface
    {
        return $this->authenticateTokenResult($plainToken, $now)?->user;
    }

    public function authenticateTokenResult(string $plainToken, ?int $now = null): ?ApiTokenAuthenticationResult
    {
        $currentTime = $now ?? $this->manager->now();
        $token = $this->manager->find($plainToken, $currentTime);

        if ($token === null) {
            return null;
        }

        $user = $this->provider->retrieveById($token->userId);

        if ($user === null) {
            return null;
        }

        $this->manager->touch($token->id, $currentTime);

        return new ApiTokenAuthenticationResult($user, $token->withLastUsedAt($currentTime));
    }

    public function hasToken(ServerRequestInterface $request): bool
    {
        return $this->tokensFromRequest($request) !== [];
    }

    public function login(ServerRequestInterface $request, UserInterface $user): void
    {
        throw new AuthenticationException('API token guard is stateless and does not support login.');
    }

    public function logout(ServerRequestInterface $request): void
    {
        throw new AuthenticationException('API token guard is stateless and does not support logout.');
    }

    /**
     * @param list<string>|null $permissions
     * @param array<string, mixed> $metadata
     */
    public function issueToken(
        string $userId,
        string $name,
        ?array $permissions = null,
        ?int $expiresAt = null,
        array $metadata = [],
    ): IssuedApiToken {
        return $this->manager->issue($userId, $name, $permissions, $expiresAt, $metadata);
    }

    /**
     * @return list<string>
     */
    public function tokensFromRequest(ServerRequestInterface $request): array
    {
        $tokens = [];
        $bearer = null;

        if ($this->allowBearer) {
            $bearer = JwtGuard::bearerToken($request);

            if ($bearer !== null) {
                $tokens[] = $bearer;
            }
        }

        if ($this->allowApiKey) {
            foreach ($request->getHeader($this->apiKeyHeader) as $header) {
                $candidate = trim($header);

                if ($candidate === '' || strcspn($candidate, " \t\n\r\f\v") !== strlen($candidate)) {
                    continue;
                }

                if ($candidate !== $bearer) {
                    $tokens[] = $candidate;
                }

                break;
            }
        }

        return $tokens;
    }
}
