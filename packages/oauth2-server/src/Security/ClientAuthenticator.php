<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Security;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\OAuth2\Server\Exception\InvalidClientException;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;

final class ClientAuthenticator
{
    private const WHITESPACE = " \t\n\r\f\v";

    public function __construct(
        private readonly ClientStoreInterface $clients,
        private readonly ?string $clientSecretPepper = null,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function authenticate(ServerRequestInterface $request, array $params): Client
    {
        $authorizationHeaders = $request->getHeader('Authorization');

        if (count($authorizationHeaders) > 1) {
            throw new InvalidClientException('Multiple Authorization headers are not allowed');
        }

        $authorization = $authorizationHeaders !== [] ? trim($authorizationHeaders[0]) : null;
        $basicCredentials = $authorization !== null && $authorization !== ''
            ? $this->parseBasic($authorization)
            : null;

        if ($basicCredentials !== null && (array_key_exists('client_id', $params) || array_key_exists('client_secret', $params))) {
            throw new InvalidRequestException('Multiple client authentication methods are not allowed');
        }

        if ($basicCredentials !== null) {
            $clientId = $basicCredentials[0];
            $secret = $basicCredentials[1];
            $hasSecret = true;
        } else {
            $clientId = $params['client_id'] ?? '';

            if ($clientId === '') {
                throw new InvalidClientException('Client authentication failed');
            }

            $hasSecret = array_key_exists('client_secret', $params);
            $secret = $params['client_secret'] ?? '';
        }

        $client = $this->clients->find($clientId);

        if ($client === null) {
            throw new InvalidClientException('Client authentication failed');
        }

        if ($client->isPublic()) {
            if ($basicCredentials !== null) {
                throw new InvalidClientException('Public clients must not use HTTP Basic authentication');
            }

            if ($hasSecret && $secret !== '') {
                throw new InvalidClientException('Public clients must not send a client secret');
            }

            if ($client->tokenEndpointAuthMethod !== 'none') {
                throw new InvalidClientException('Client authentication method is not allowed');
            }

            return $client;
        }

        $method = $basicCredentials !== null ? 'client_secret_basic' : ($hasSecret ? 'client_secret_post' : 'none');

        if ($method !== $client->tokenEndpointAuthMethod) {
            throw new InvalidClientException('Client authentication method is not allowed');
        }

        if (!$hasSecret || $secret === '' || !$client->checkSecret($secret, $this->clientSecretPepper)) {
            throw new InvalidClientException('Client authentication failed');
        }

        return $client;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function parseBasic(string $authorization): array
    {
        if (strlen($authorization) < 7 || strncasecmp($authorization, 'Basic', 5) !== 0) {
            throw new InvalidClientException('Unsupported client authentication method');
        }

        $offset = strspn($authorization, self::WHITESPACE, 5);

        if ($offset === 0) {
            throw new InvalidClientException('Unsupported client authentication method');
        }

        $token = substr($authorization, 5 + $offset);

        if ($token === '' || strpbrk($token, self::WHITESPACE) !== false) {
            throw new InvalidClientException('Unsupported client authentication method');
        }

        $decoded = base64_decode($token, true);

        if ($decoded === false) {
            throw new InvalidClientException('Malformed Basic authentication credentials');
        }

        $separator = strpos($decoded, ':');

        if ($separator === false) {
            throw new InvalidClientException('Malformed Basic authentication credentials');
        }

        $rawClientId = substr($decoded, 0, $separator);
        $rawSecret = substr($decoded, $separator + 1);
        $clientId = str_contains($rawClientId, '%') || str_contains($rawClientId, '+') ? urldecode($rawClientId) : $rawClientId;
        $secret = str_contains($rawSecret, '%') || str_contains($rawSecret, '+') ? urldecode($rawSecret) : $rawSecret;

        if ($clientId === '') {
            throw new InvalidClientException('Client authentication failed');
        }

        return [$clientId, $secret];
    }
}
