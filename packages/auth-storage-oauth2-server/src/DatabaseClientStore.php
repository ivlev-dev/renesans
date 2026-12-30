<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\OAuth2\Server;

use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;
use Renesans\OAuth2\Server\Store\StoreException;

final class DatabaseClientStore extends AbstractDatabaseStore implements ClientStoreInterface
{
    public function save(Client $client): void
    {
        try {
            $redirectUris = self::encodeJson($client->redirectUris);
            $allowedGrantTypes = self::encodeJson($client->allowedGrantTypes);
            $scopes = self::encodeJson($client->scopeSet()->toArray());
            $jwks = self::encodeJson($client->jwks);
        } catch (InvalidArgumentException $error) {
            throw new StoreException('Unable to encode OAuth2 client payload', 0, $error);
        }

        $this->run(
            fn (): int => $this->upsert(
                TableNames::CLIENTS,
                [
                    'client_id',
                    'name',
                    'secret_hash',
                    'redirect_uris',
                    'allowed_grant_types',
                    'scopes',
                    'confidential',
                    'token_endpoint_auth_method',
                    'require_pushed_authorization_requests',
                    'jwks',
                ],
                [
                    $client->clientId,
                    $client->name,
                    $client->secretHash,
                    $redirectUris,
                    $allowedGrantTypes,
                    $scopes,
                    self::boolToInt($client->confidential),
                    $client->tokenEndpointAuthMethod,
                    self::boolToInt($client->requirePushedAuthorizationRequests),
                    $jwks,
                ],
            ),
            'Failed to save OAuth2 client',
            StoreException::class,
        );
    }

    public function addClient(Client $client): void
    {
        $this->save($client);
    }

    public function find(string $clientId): ?Client
    {
        if ($clientId === '') {
            return null;
        }

        $table = $this->table(TableNames::CLIENTS);
        $row = $this->run(
            fn (): ?array => $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('client_id') . ' = ?',
                [$clientId],
            )->first(),
            'Failed to find OAuth2 client',
            StoreException::class,
        );

        if ($row === null) {
            return null;
        }

        $client = $this->decode($row);

        if ($client === null) {
            $this->run(
                fn (): mixed => $this->deleteRow(TableNames::CLIENTS, 'client_id', $clientId),
                'Failed to delete corrupted OAuth2 client',
                StoreException::class,
            );

            return null;
        }

        return $client;
    }

    public function remove(string $clientId): void
    {
        if ($clientId === '') {
            return;
        }

        $this->run(
            fn (): mixed => $this->deleteRow(TableNames::CLIENTS, 'client_id', $clientId),
            'Failed to remove OAuth2 client',
            StoreException::class,
        );
    }

    public function count(): int
    {
        return $this->run(
            fn (): int => $this->countRows(TableNames::CLIENTS),
            'Failed to count OAuth2 clients',
            StoreException::class,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(array $row): ?Client
    {
        try {
            return new Client(
                clientId: self::decodeString($row['client_id'] ?? null, 'client_id'),
                name: self::decodeString($row['name'] ?? null, 'name'),
                secretHash: self::decodeNullableString($row['secret_hash'] ?? null, 'secret_hash'),
                redirectUris: self::decodeStringList($row['redirect_uris'] ?? null, 'redirect_uris'),
                allowedGrantTypes: self::decodeStringList($row['allowed_grant_types'] ?? null, 'allowed_grant_types'),
                scopes: self::decodeStringList($row['scopes'] ?? null, 'scopes'),
                confidential: self::decodeBool($row['confidential'] ?? null, 'confidential'),
                tokenEndpointAuthMethod: self::decodeString($row['token_endpoint_auth_method'] ?? null, 'token_endpoint_auth_method'),
                requirePushedAuthorizationRequests: self::decodeNullableBool(
                    self::decodeRequiredField($row, 'require_pushed_authorization_requests'),
                    'require_pushed_authorization_requests',
                ) ?? false,
                jwks: self::decodeJwks(self::decodeRequiredField($row, 'jwks')),
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function decodeJwks(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        $decoded = self::decodeJson($value);

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Stored auth storage field "jwks" must be a JSON array.');
        }

        $jwks = [];

        foreach ($decoded as $key => $entry) {
            if (!is_array($entry)) {
                throw new InvalidArgumentException('Stored auth storage field "jwks" must contain JSON arrays.');
            }

            $jwks[$key] = $entry;
        }

        return $jwks;
    }
}
