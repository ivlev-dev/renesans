<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Endpoint;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Closure;
use Renesans\OAuth2\Server\Device\DeviceAuthorizationService;
use Renesans\OAuth2\Server\Device\DeviceUserCodeRateLimiterInterface;
use Renesans\OAuth2\Server\Device\InMemoryDeviceUserCodeRateLimiter;
use Renesans\OAuth2\Server\Model\DeviceAuthorization;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\DeviceCodeStoreInterface;
use Renesans\OAuth2\Server\Support\FormParser;
use Renesans\OAuth2\Server\Support\ResponseFactory;

final class DeviceVerificationEndpoint implements RequestHandlerInterface
{
    private readonly DeviceAuthorizationService $service;

    private readonly DeviceUserCodeRateLimiterInterface $rateLimiter;

    private readonly ?string $csrfSecret;

    /**
     * @var (Closure(ServerRequestInterface, array<string, string>): bool)|null
     */
    private readonly ?Closure $csrfValidator;

    public function __construct(
        DeviceCodeStoreInterface|DeviceAuthorizationService $storeOrService,
        private readonly ?ServerOptions $options = null,
        ?DeviceUserCodeRateLimiterInterface $rateLimiter = null,
        ?Closure $csrfValidator = null,
        ?string $csrfSecret = null,
        private readonly bool $allowOriginlessBrowserRequests = false,
    ) {
        $this->service = $storeOrService instanceof DeviceAuthorizationService
            ? $storeOrService
            : new DeviceAuthorizationService($storeOrService, $this->options ?? new ServerOptions());
        $clock = $this->options !== null ? Closure::fromCallable(fn (): int => $this->options->now()) : null;
        $this->rateLimiter = $rateLimiter ?? new InMemoryDeviceUserCodeRateLimiter(10, 900, $clock);
        $this->csrfValidator = $csrfValidator;

        if ($csrfSecret !== null && $csrfSecret === '') {
            throw new \InvalidArgumentException('CSRF secret must not be empty');
        }

        $optionsSecret = $this->options !== null ? $this->options->deviceVerificationCsrfSecret : null;
        $resolvedSecret = $csrfSecret ?? $optionsSecret;

        if ($resolvedSecret === null && $csrfValidator === null) {
            throw new \InvalidArgumentException(
                'Device verification endpoint requires a CSRF secret (deviceVerificationCsrfSecret/csrfSecret) or a csrfValidator callback',
            );
        }

        $this->csrfSecret = $resolvedSecret;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'POST') {
            return ResponseFactory::oauthError(new InvalidRequestException('Verification endpoint supports GET and POST'));
        }

        $rateLimiter = $this->rateLimiter;

        try {
            $params = $method === 'GET' ? FormParser::parseQuery($request) : FormParser::parseBody($request);
            $rawUserCode = $params['user_code'] ?? '';

            if ($rawUserCode === '') {
                throw new InvalidRequestException('Missing user_code');
            }

            $rateKey = $this->rateLimitKey($request);

            if (!$rateLimiter->allow($rateKey)) {
                return ResponseFactory::json([
                    'error' => 'invalid_request',
                    'error_description' => 'Too many verification attempts',
                ], 429);
            }

            $authorization = $this->service->findByUserCode($rawUserCode);

            if ($authorization === null) {
                $rateLimiter->recordFailure($rateKey);

                throw new InvalidRequestException('Invalid or expired user code');
            }

            if ($method === 'GET') {
                $response = [
                    'client_id' => $authorization->clientId,
                    'scope' => $authorization->scopes->toString(),
                    'status' => $authorization->status(),
                    'expires_in' => max(0, $authorization->expiresAt - ($this->options?->now() ?? time())),
                ];

                if ($this->csrfSecret !== null) {
                    $response['csrf_token'] = $this->csrfToken($authorization);
                }

                return ResponseFactory::json($response);
            }

            $this->validateCsrf($request, $params, $authorization);

            $action = $params['action'] ?? '';

            if ($action !== 'approve' && $action !== 'deny') {
                throw new InvalidRequestException('Missing or invalid action');
            }

            $userId = $this->resolveUserId($request);

            if ($userId === '') {
                throw new InvalidRequestException('User authentication is required', 401);
            }

            if ($action === 'deny') {
                $denied = $this->service->deny($rawUserCode, $params['error'] ?? 'access_denied');

                return ResponseFactory::json([
                    'status' => $denied->status(),
                    'client_id' => $denied->clientId,
                ]);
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
    /**
     * @param array<string, string> $params
     */
    private function validateCsrf(ServerRequestInterface $request, array $params, DeviceAuthorization $authorization): void
    {
        $browserRequest = $this->isBrowserRequest($request);
        $this->validateOrigin($request, $browserRequest);

        if (!$browserRequest && $request->getAttribute('deviceVerificationVerified') === true) {
            return;
        }

        if ($this->csrfSecret !== null) {
            $provided = $params['csrf_token'] ?? '';

            if ($provided === '' || !hash_equals($this->csrfToken($authorization), $provided)) {
                throw new InvalidRequestException('CSRF validation failed', 403);
            }
        }

        if ($this->csrfValidator !== null) {
            if (!($this->csrfValidator)($request, $params)) {
                throw new InvalidRequestException('CSRF validation failed', 403);
            }
        }

        if ($this->csrfSecret === null && $this->csrfValidator === null) {
            throw new InvalidRequestException('CSRF validation failed', 403);
        }
    }

    private function isBrowserRequest(ServerRequestInterface $request): bool
    {
        if ($request->getHeaderLine('Cookie') !== '') {
            return true;
        }

        if ($request->getHeaderLine('Origin') !== '' || $request->getHeaderLine('Referer') !== '') {
            return true;
        }

        return $request->getHeaderLine('Sec-Fetch-Site') !== '' || $request->getHeaderLine('Sec-Fetch-Mode') !== '';
    }

    private function validateOrigin(ServerRequestInterface $request, bool $browserRequest): void
    {
        if (!$browserRequest) {
            return;
        }

        $expected = $this->originOf((string) $request->getUri());

        if ($expected === null) {
            throw new InvalidRequestException('Unable to determine verification request origin', 403);
        }

        $origin = trim($request->getHeaderLine('Origin'));
        $referer = trim($request->getHeaderLine('Referer'));

        if ($origin !== '') {
            if ($this->originOf($origin) !== $expected) {
                throw new InvalidRequestException('Cross-origin verification request is not allowed', 403);
            }
        }

        if ($referer !== '') {
            if ($this->originOf($referer) !== $expected) {
                throw new InvalidRequestException('Cross-origin verification request is not allowed', 403);
            }
        }

        $fetchSite = strtolower(trim($request->getHeaderLine('Sec-Fetch-Site')));

        if ($fetchSite !== '' && !in_array($fetchSite, ['same-origin', 'none'], true)) {
            throw new InvalidRequestException('Cross-origin verification request is not allowed', 403);
        }

        if ($origin === '' && $referer === '' && $fetchSite === '' && !$this->allowOriginlessBrowserRequests) {
            throw new InvalidRequestException('Origin or Referer header is required for browser verification requests', 403);
        }
    }

    private function originOf(string $url): ?string
    {
        $parts = parse_url($url);

        if (!is_array($parts)) {
            return null;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';

        if ($scheme === '' || $host === '') {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        $hostPart = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host;

        return $scheme . '://' . $hostPart . ($port !== null ? ':' . $port : '');
    }

    private function csrfToken(DeviceAuthorization $authorization): string
    {
        if ($this->csrfSecret === null) {
            throw new InvalidRequestException('CSRF validation failed', 403);
        }

        return hash_hmac(
            'sha256',
            $authorization->userCode . "\0" . $authorization->expiresAt,
            $this->csrfSecret,
        );
    }

    private function resolveUserId(ServerRequestInterface $request): string
    {
        $attribute = $request->getAttribute('userId');

        if (is_string($attribute) && $attribute !== '') {
            return $attribute;
        }

        $fallback = $request->getAttribute('user_id');

        if (is_string($fallback) && $fallback !== '') {
            return $fallback;
        }

        return '';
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
