<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Renesans\Http\Message\Request;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\Oidc\Client\Internal\OidcHttpTransport;
use Renesans\Oidc\Exception\OidcProviderException;
use Renesans\Oidc\Support\Url;

final class TokenClient
{
    /**
     * @var array<string, string>
     */
    private readonly array $baseHeaders;

    private readonly ClientInterface $httpClient;

    public function __construct(
        private readonly OidcOptions $options,
        ClientInterface $httpClient,
        private readonly ?DpopProofBuilder $dpopProofBuilder = null,
        bool $allowUnsafeRedirectingClient = false,
    ) {
        $this->httpClient = OidcHttpTransport::wrap(
            $httpClient,
            $this->options->allowInsecureHttp,
            $allowUnsafeRedirectingClient,
        );
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
        ];

        if ($options->tokenEndpointAuthMethod === OidcOptions::AUTH_CLIENT_SECRET_BASIC) {
            $credentials = rawurlencode($options->clientId)
                . ':'
                . rawurlencode($options->clientSecret ?? '');
            $headers['Authorization'] = 'Basic ' . base64_encode($credentials);
        }

        $this->baseHeaders = $headers;
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    public function request(string $endpoint, array $params): array
    {
        return $this->requestEndpoint($endpoint, $params);
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    public function requestEndpoint(string $endpoint, array $params): array
    {
        $issuerHost = Url::hostOf($this->options->issuer);
        $endpointHost = Url::hostOf($endpoint);

        if (
            !Url::isHttpUrl($endpoint, $this->options->allowInsecureHttp)
            || $endpointHost === null
            || $issuerHost === null
            || (!Url::hostMatches($endpointHost, $issuerHost)
                && !Url::isHostInPatterns($endpointHost, $this->options->allowedEndpointHosts))
        ) {
            throw new OidcProviderException('Token endpoint URL is not allowed by the issuer policy');
        }

        $method = $this->options->tokenEndpointAuthMethod;

        if ($method === OidcOptions::AUTH_CLIENT_SECRET_POST) {
            $params['client_id'] = $this->options->clientId;
            $params['client_secret'] = $this->options->clientSecret ?? '';
        } elseif ($method !== OidcOptions::AUTH_CLIENT_SECRET_BASIC) {
            $params['client_id'] = $this->options->clientId;
        }

        $body = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $request = new Request('POST', $endpoint, $this->baseHeaders, $body);

        if ($this->dpopProofBuilder !== null) {
            $request = $request->withHeader('DPoP', $this->dpopProofBuilder->build('POST', $endpoint, now: $this->options->now()));
        }

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new OidcProviderException('Token request failed: ' . $exception->getMessage(), 0, null, null);
        }

        $status = $response->getStatusCode();
        $rawBody = (string) $response->getBody();
        $decoded = $this->decodeObject($rawBody);
        $error = $decoded !== null && isset($decoded['error']) && is_string($decoded['error']) && $decoded['error'] !== ''
            ? $decoded['error']
            : null;
        $description = $decoded !== null && isset($decoded['error_description']) && is_string($decoded['error_description'])
            ? $decoded['error_description']
            : null;

        if ($status >= 300 && $status < 400) {
            throw new OidcProviderException(
                'Token endpoint redirected with HTTP ' . $status . '; redirects are not allowed',
                $status,
            );
        }

        if ($status < 200 || $status >= 300) {
            $message = 'Token request failed with HTTP ' . $status;

            if ($error !== null) {
                $message .= ': ' . $error;
            }

            if ($description !== null && $description !== '') {
                $message .= ' (' . $description . ')';
            }

            throw new OidcProviderException($message, $status, $error, $description);
        }

        if ($decoded === null) {
            throw new OidcProviderException('Token endpoint returned invalid JSON', $status);
        }

        if ($error !== null) {
            $message = 'Token request failed: ' . $error;

            if ($description !== null && $description !== '') {
                $message .= ' (' . $description . ')';
            }

            throw new OidcProviderException($message, $status, $error, $description);
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeObject(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            return null;
        }

        foreach ($decoded as $key => $_) {
            if (!is_string($key)) {
                return null;
            }
        }

        return $decoded;
    }
}
