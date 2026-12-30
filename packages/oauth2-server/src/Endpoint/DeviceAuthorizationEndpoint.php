<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Endpoint;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\OAuth2\Server\Device\DeviceAuthorizationService;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\InvalidScopeException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\Exception\UnauthorizedClientException;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\DeviceAuthorization;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\ClientAuthenticator;
use Renesans\OAuth2\Server\Security\InMemoryRateLimiter;
use Renesans\OAuth2\Server\Security\RateLimiterInterface;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;
use Renesans\OAuth2\Server\Store\DeviceCodeStoreInterface;
use Renesans\OAuth2\Server\Support\FormParser;
use Renesans\OAuth2\Server\Support\ResponseFactory;

final class DeviceAuthorizationEndpoint implements RequestHandlerInterface
{
    private readonly ClientAuthenticator $authenticator;

    private readonly DeviceAuthorizationService $service;

    private readonly ?ScopeSet $allowedScopes;

    /**
     * @var \WeakMap<Client, ScopeSet>
     */
    private readonly \WeakMap $effectiveScopes;

    private readonly RateLimiterInterface $rateLimiter;

    public function __construct(
        ClientStoreInterface $clients,
        DeviceCodeStoreInterface $store,
        private readonly ServerOptions $options = new ServerOptions(),
        ?DeviceAuthorizationService $service = null,
        ?RateLimiterInterface $rateLimiter = null,
    ) {
        $this->authenticator = new ClientAuthenticator($clients, $this->options->clientSecretPepper);
        $this->rateLimiter = $rateLimiter ?? new InMemoryRateLimiter(60, 60, fn (): int => $this->options->now());
        $this->service = $service ?? new DeviceAuthorizationService($store, $this->options);
        $this->allowedScopes = $this->options->allowedScopes !== null
            ? ScopeSet::fromArray($this->options->allowedScopes)
            : null;
        $this->effectiveScopes = new \WeakMap();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $params = FormParser::parseBody($request);
            $client = $this->authenticator->authenticate($request, $params);

            if (!$client->supportsGrant(DeviceAuthorization::GRANT_TYPE)) {
                throw new UnauthorizedClientException();
            }

            $serverParams = $request->getServerParams();
            $remote = $serverParams['REMOTE_ADDR'] ?? 'default';
            $rateKey = $client->clientId . ':' . (is_string($remote) && $remote !== '' ? $remote : 'default');

            if (!$this->rateLimiter->allow($rateKey)) {
                return ResponseFactory::json([
                    'error' => 'invalid_request',
                    'error_description' => 'Too many device authorization requests',
                ], 429);
            }

            $scopes = $this->resolveScopes($client, array_key_exists('scope', $params) ? $params['scope'] : null);
            $deviceCode = $this->service->createAuthorization($client, $scopes);

            return ResponseFactory::json($deviceCode->toArray());
        } catch (OAuth2Exception $exception) {
            return ResponseFactory::oauthError($exception);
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
        } catch (InvalidArgumentException) {
            throw new InvalidScopeException('Invalid scope value');
        }

        if (!$requested->isSubsetOf($allowed)) {
            throw new InvalidScopeException('Requested scope exceeds allowed scope');
        }

        return $requested;
    }
}
