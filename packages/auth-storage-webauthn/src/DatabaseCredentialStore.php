<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\WebAuthn;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\WebAuthn\Credential;
use Renesans\WebAuthn\CredentialNotFoundException;
use Renesans\WebAuthn\CredentialStoreInterface;
use Renesans\WebAuthn\WebAuthnException;

final class DatabaseCredentialStore extends AbstractDatabaseStore implements CredentialStoreInterface
{
    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        ConnectionInterface $connection,
        string $tablePrefix = '',
        ?Closure $clock = null,
    ) {
        parent::__construct($connection, $tablePrefix, $clock);
    }

    public function save(Credential $credential): void
    {
        try {
            $transports = self::encodeJson($credential->transports);
        } catch (InvalidArgumentException $error) {
            throw new WebAuthnException('Unable to encode credential data.', 0, $error);
        }

        $table = $this->table(TableNames::WEBAUTHN_CREDENTIALS);

        $this->run(
            fn (): int => $this->upsert(
                TableNames::WEBAUTHN_CREDENTIALS,
                [
                    'credential_id',
                    'user_id',
                    'public_key_cose',
                    'user_name',
                    'display_name',
                    'sign_count',
                    'aaguid',
                    'transports',
                    'created_at',
                    'updated_at',
                    'backup_eligible',
                    'backup_state',
                ],
                [
                    $credential->credentialId,
                    $credential->userId,
                    $credential->publicKeyCose,
                    $credential->userName,
                    $credential->displayName,
                    $credential->signCount,
                    $credential->aaguid,
                    $transports,
                    $credential->createdAt,
                    $credential->updatedAt,
                    self::boolToInt($credential->backupEligible),
                    self::boolToInt($credential->backupState),
                ],
            ),
            'Credential store operation failed.',
            WebAuthnException::class,
        );
    }

    public function findByCredentialId(string $credentialId): ?Credential
    {
        $table = $this->table(TableNames::WEBAUTHN_CREDENTIALS);

        $row = $this->run(
            fn (): ?array => $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('credential_id') . ' = ?',
                [$credentialId],
            )->first(),
            'Credential store operation failed.',
            WebAuthnException::class,
        );

        if ($row === null) {
            return null;
        }

        return $this->decode($row);
    }

    public function findByUserId(string $userId): array
    {
        $table = $this->table(TableNames::WEBAUTHN_CREDENTIALS);

        $rows = $this->run(
            fn (): array => $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('user_id') . ' = ?'
                . ' ORDER BY ' . $this->column('created_at') . ' ASC, ' . $this->column('credential_id') . ' ASC',
                [$userId],
            )->rows(),
            'Credential store operation failed.',
            WebAuthnException::class,
        );

        $credentials = [];

        foreach ($rows as $row) {
            $credentials[] = $this->decode($row);
        }

        return $credentials;
    }

    public function updateSignCount(string $credentialId, int $signCount): void
    {
        if ($signCount < 0) {
            throw new InvalidArgumentException('Sign count must not be negative.');
        }

        $table = $this->table(TableNames::WEBAUTHN_CREDENTIALS);

        $this->run(function () use ($table, $credentialId, $signCount): void {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('credential_id') . ' = ?',
                [$credentialId],
            )->first();

            if ($row === null) {
                throw new CredentialNotFoundException('Credential not found.');
            }

            $this->decode($row);
            $this->connection->execute(
                'UPDATE ' . $table . ' SET ' . $this->column('sign_count') . ' = ?, '
                . $this->column('updated_at') . ' = ? WHERE ' . $this->column('credential_id') . ' = ?',
                [$signCount, $this->now(), $credentialId],
            );
        }, 'Credential store operation failed.', WebAuthnException::class);
    }

    public function delete(string $credentialId): void
    {
        $this->run(
            fn (): mixed => $this->deleteRow(TableNames::WEBAUTHN_CREDENTIALS, 'credential_id', $credentialId),
            'Credential store operation failed.',
            WebAuthnException::class,
        );
    }

    public function count(): int
    {
        return $this->run(
            fn (): int => $this->countRows(TableNames::WEBAUTHN_CREDENTIALS),
            'Credential store operation failed.',
            WebAuthnException::class,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(array $row): Credential
    {
        try {
            $transports = self::decodeStringList($row['transports'] ?? null, 'transports');

            return new Credential(
                credentialId: self::decodeString($row['credential_id'] ?? null, 'credential_id'),
                userId: self::decodeString($row['user_id'] ?? null, 'user_id'),
                publicKeyCose: self::decodeString($row['public_key_cose'] ?? null, 'public_key_cose'),
                userName: self::decodeString($row['user_name'] ?? null, 'user_name'),
                displayName: self::decodeString($row['display_name'] ?? null, 'display_name'),
                signCount: self::decodeInt($row['sign_count'] ?? null, 'sign_count'),
                aaguid: self::decodeString($row['aaguid'] ?? null, 'aaguid'),
                transports: $transports,
                createdAt: self::decodeInt($row['created_at'] ?? null, 'created_at'),
                updatedAt: self::decodeInt($row['updated_at'] ?? null, 'updated_at'),
                backupEligible: self::decodeBool($row['backup_eligible'] ?? null, 'backup_eligible'),
                backupState: self::decodeBool($row['backup_state'] ?? null, 'backup_state'),
            );
        } catch (InvalidArgumentException $error) {
            throw new WebAuthnException('Stored credential data is invalid.', 0, $error);
        }
    }
}
