<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Endpoint;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\OAuth2\Server\Device\DeviceAuthorizationService;
use Renesans\OAuth2\Server\Device\DeviceUserCodeRateLimiterInterface;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\DeviceCodeStoreInterface;
use Renesans\OAuth2\Server\Support\FormParser;
use Renesans\OAuth2\Server\Support\ResponseFactory;

final class DeviceVerificationEndpoint implements RequestHandlerInterface
{
    private readonly DeviceAuthorizationService $service;

    public function __construct(
        DeviceCodeStoreInterface|DeviceAuthorizationService $storeOrService,
        private readonly ?ServerOptions $options = null,
        private readonly ?DeviceUserCodeRateLimiterInterface $rateLimiter = null,
    ) {
        $this->service = $storeOrService instanceof DeviceAuthorizationService
            ? $storeOrService
            : new DeviceAuthorizationService($storeOrService, $this->options ?? new ServerOptions());
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'POST') {
            return ResponseFactory::oauthError(new InvalidRequestException('Verification endpoint supports GET and POST'));
        }

        try {
            $params = $method === 'GET' ? FormParser::parseQuery($request) : FormParser::parseBody($request);
            $rawUserCode = $params['user_code'] ?? '';

            if ($rawUserCode === '') {
                throw new InvalidRequestException('Missing user_code');
            }

            $rateKey = $this->rateLimitKey($request);

            if ($this->rateLimiter !== null && !$this->rateLimiter->allow($rateKey)) {
                return ResponseFactory::json([
                    'error' => 'invalid_request',
                    'error_description' => 'Too many verification attempts',
                ], 429);
            }

            $authorization = $this->service->findByUserCode($rawUserCode);

            if ($authorization === null) {
                $this->rateLimiter?->recordFailure($rateKey);

                throw new InvalidRequestException('Invalid or expired user code');
            }

            if ($method === 'GET') {
                return ResponseFactory::json([
                    'user_code' => $authorization->formattedUserCode(),
                    'client_id' => $authorization->clientId,
                    'scope' => $authorization->scopes->toString(),
                    'status' => $authorization->status(),
                    'expires_in' => max(0, $authorization->expiresAt - ($this->options?->now() ?? time())),
                ]);
            }

            $action = $params['action'] ?? '';

            if ($action !== 'approve' && $action !== 'deny') {
                throw new InvalidRequestException('Missing or invalid action');
            }

            if ($action === 'deny') {
                $denied = $this->service->deny($rawUserCode, $params['error'] ?? 'access_denied');

                return ResponseFactory::json([
                    'status' => $denied->status(),
                    'client_id' => $denied->clientId,
                ]);
            }

            $userId = $this->resolveUserId($request, $params);

            if ($userId === '') {
                throw new InvalidRequestException('Missing userId');
            }

            $approved = $this->service->approve($rawUserCode, $userId);

            return ResponseFactory::json([
                'status' => $approved->status(),
                'client_id' => $approved->clientId,
                'scope' => $approved->approvedScopes()->toString(),
            ]);
        } catch (OAuth2Exception $exception) {
            return ResponseFactory::oauthError($exception);
        }
    }

    /**
     * @param array<string, string> $params
     */
    private function resolveUserId(ServerRequestInterface $request, array $params): string
    {
        $attribute = $request->getAttribute('userId');

        if (is_string($attribute) && $attribute !== '') {
            return $attribute;
        }

        $fallback = $request->getAttribute('user_id');

        if (is_string($fallback) && $fallback !== '') {
            return $fallback;
        }

        return $params['user_id'] ?? '';
    }

    private function rateLimitKey(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();
        $remote = $serverParams['REMOTE_ADDR'] ?? null;

        if (is_string($remote) && $remote !== '') {
            return $remote;
        }

        return 'default';
    }
}
