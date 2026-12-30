<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Device;

use InvalidArgumentException;
use Renesans\OAuth2\Server\Exception\AccessDeniedException;
use Renesans\OAuth2\Server\Exception\AuthorizationPendingException;
use Renesans\OAuth2\Server\Exception\ExpiredTokenException;
use Renesans\OAuth2\Server\Exception\InvalidGrantException;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\InvalidScopeException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\Exception\ServerErrorException;
use Renesans\OAuth2\Server\Exception\SlowDownException;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\DeviceAuthorization;
use Renesans\OAuth2\Server\Model\DeviceCode;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\DeviceCodeStoreInterface;
use Renesans\OAuth2\Server\Support\UriHelper;

final class DeviceAuthorizationService
{
    private const USER_CODE_ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ23456789';

    private const USER_CODE_ALPHABET_LENGTH = 28;

    private const USER_CODE_REJECTION_LIMIT = 252;

    private const USER_CODE_LENGTH = 8;

    public function __construct(
        private readonly DeviceCodeStoreInterface $store,
        private readonly ServerOptions $options = new ServerOptions(),
    ) {
    }

    public function store(): DeviceCodeStoreInterface
    {
        return $this->store;
    }

    public function createAuthorization(Client $client, ScopeSet $scopes, ?string $verificationUri = null): DeviceCode
    {
        if (!$scopes->isSubsetOf($client->scopeSet())) {
            throw new InvalidScopeException('Requested scope exceeds allowed scope');
        }

        $resolvedVerificationUri = $verificationUri
            ?? $this->options->deviceVerificationUri
            ?? ($this->options->issuer !== null ? rtrim($this->options->issuer, '/') . '/device/verify' : null);

        if ($resolvedVerificationUri === null || $resolvedVerificationUri === '') {
            throw new ServerErrorException('Device verification URI is not configured');
        }

        $now = $this->options->now();
        $userCode = $this->generateUniqueUserCode();
        $rawDeviceCode = TokenGenerator::generateCode();
        $authorization = new DeviceAuthorization(
            deviceCodeHash: TokenGenerator::hash($rawDeviceCode),
            userCode: $userCode,
            clientId: $client->clientId,
            scopes: $scopes,
            expiresAt: $now + $this->options->deviceCodeTtl,
            createdAt: $now,
            interval: $this->options->devicePollingInterval,
        );

        $this->store->save($authorization);

        return new DeviceCode(
            deviceCode: $rawDeviceCode,
            userCode: $userCode,
            authorization: $authorization,
            expiresIn: $this->options->deviceCodeTtl,
            interval: $authorization->interval(),
            verificationUri: $resolvedVerificationUri,
            verificationUriComplete: UriHelper::appendQuery($resolvedVerificationUri, ['user_code' => $userCode]),
        );
    }

    public function poll(Client $client, string $rawDeviceCode): DeviceAuthorization
    {
        if ($rawDeviceCode === '') {
            throw new InvalidRequestException('Missing device_code');
        }

        $hash = TokenGenerator::hash($rawDeviceCode);
        $authorization = $this->store->findByDeviceCodeHash($hash);

        if ($authorization === null) {
            throw new InvalidGrantException('Invalid device code');
        }

        if ($authorization->clientId !== $client->clientId) {
            throw new InvalidGrantException('Device code was issued to another client');
        }

        $now = $this->options->now();

        if ($authorization->isExpired($now)) {
            $this->store->deleteByDeviceCodeHash($hash);

            throw new ExpiredTokenException();
        }

        if ($authorization->isDenied()) {
            $error = $authorization->denyError();
            $this->store->deleteByDeviceCodeHash($hash);

            if ($error === 'access_denied') {
                throw new AccessDeniedException('The resource owner denied the request', 400);
            }

            throw new OAuth2Exception($error, 'The resource owner denied the request', 400);
        }

        if ($authorization->isApproved()) {
            return $authorization;
        }

        $lastPolledAt = $authorization->lastPolledAt();

        if ($lastPolledAt !== null && $now - $lastPolledAt < $authorization->interval()) {
            $authorization->increaseInterval();
            $authorization->recordPoll($now);
            $this->store->save($authorization);

            throw new SlowDownException();
        }

        $authorization->recordPoll($now);
        $this->store->save($authorization);

        throw new AuthorizationPendingException();
    }

    public function consumeApproved(DeviceAuthorization $authorization): DeviceAuthorization
    {
        $consumed = $this->store->consumeByDeviceCodeHash($authorization->deviceCodeHash);

        if ($consumed === null) {
            throw new InvalidGrantException('Invalid device code');
        }

        return $consumed;
    }

    public function findByUserCode(string $rawUserCode): ?DeviceAuthorization
    {
        $userCode = self::normalizeUserCode($rawUserCode);

        if ($userCode === null) {
            return null;
        }

        $authorization = $this->store->findByUserCode($userCode);

        if ($authorization === null) {
            return null;
        }

        if ($authorization->isExpired($this->options->now())) {
            $this->store->deleteByDeviceCodeHash($authorization->deviceCodeHash);

            return null;
        }

        return $authorization;
    }

    public function approve(string $rawUserCode, string $userId, ?ScopeSet $scopes = null): DeviceAuthorization
    {
        if ($userId === '') {
            throw new InvalidRequestException('Approved device authorization requires a userId');
        }

        $authorization = $this->findByUserCode($rawUserCode);

        if ($authorization === null) {
            throw new InvalidRequestException('Invalid or expired user code');
        }

        if (!$authorization->isPending()) {
            throw new InvalidRequestException('Device authorization is no longer pending');
        }

        try {
            $authorization->approve($userId, $scopes);
        } catch (InvalidArgumentException $error) {
            throw new InvalidScopeException($error->getMessage());
        }

        $this->store->save($authorization);

        return $authorization;
    }

    public function deny(string $rawUserCode, string $error = 'access_denied'): DeviceAuthorization
    {
        $authorization = $this->findByUserCode($rawUserCode);

        if ($authorization === null) {
            throw new InvalidRequestException('Invalid or expired user code');
        }

        if (!$authorization->isPending()) {
            throw new InvalidRequestException('Device authorization is no longer pending');
        }

        try {
            $authorization->deny($error);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidRequestException($exception->getMessage());
        }

        $this->store->save($authorization);

        return $authorization;
    }

    public static function normalizeUserCode(string $raw): ?string
    {
        $trimmed = trim($raw);
        $length = strlen($trimmed);

        if ($length === 9 && $trimmed[4] === '-') {
            $normalized = strtoupper($trimmed);

            if (
                strspn($normalized, self::USER_CODE_ALPHABET, 0, 4) === 4
                && strspn($normalized, self::USER_CODE_ALPHABET, 5) === 4
            ) {
                return $normalized;
            }
        } elseif ($length === self::USER_CODE_LENGTH) {
            $normalized = strtoupper($trimmed);

            if (strspn($normalized, self::USER_CODE_ALPHABET) === self::USER_CODE_LENGTH) {
                return substr($normalized, 0, 4) . '-' . substr($normalized, 4);
            }
        }

        $normalized = preg_replace('/[\s-]+/', '', $trimmed);

        if (!is_string($normalized)) {
            return null;
        }

        $normalized = strtoupper($normalized);

        if (strlen($normalized) !== self::USER_CODE_LENGTH) {
            return null;
        }

        if (strspn($normalized, self::USER_CODE_ALPHABET) !== self::USER_CODE_LENGTH) {
            return null;
        }

        return substr($normalized, 0, 4) . '-' . substr($normalized, 4);
    }

    private function generateUniqueUserCode(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = self::randomUserCode();
            $formatted = substr($code, 0, 4) . '-' . substr($code, 4);

            if ($this->store->findByUserCode($formatted) === null) {
                return $formatted;
            }
        }

        throw new ServerErrorException('Unable to allocate a unique user code');
    }

    private static function randomUserCode(): string
    {
        $code = '';

        while (strlen($code) < self::USER_CODE_LENGTH) {
            $bytes = random_bytes(16);
            $length = strlen($bytes);

            for ($index = 0; $index < $length && strlen($code) < self::USER_CODE_LENGTH; $index++) {
                $byte = ord($bytes[$index]);

                if ($byte < self::USER_CODE_REJECTION_LIMIT) {
                    $code .= self::USER_CODE_ALPHABET[$byte % self::USER_CODE_ALPHABET_LENGTH];
                }
            }
        }

        return $code;
    }
}
