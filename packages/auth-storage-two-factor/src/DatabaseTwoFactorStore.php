<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\TwoFactor;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\TwoFactor\TwoFactorException;
use Renesans\TwoFactor\TwoFactorStoreInterface;
use Throwable;

final class DatabaseTwoFactorStore extends AbstractDatabaseStore implements TwoFactorStoreInterface
{
    /**
     * @var (Closure(string, string): string)|null
     */
    private readonly ?Closure $encrypt;

    /**
     * @var (Closure(string, string): string)|null
     */
    private readonly ?Closure $decrypt;

    /**
     * @param (Closure(): int)|null $clock
     * @param (callable(string, string): string)|null $encrypt Encrypts (plaintext, AAD) -> ciphertext.
     * @param (callable(string, string): string)|null $decrypt Decrypts (ciphertext, AAD) -> plaintext.
     *
     * Both callbacks are required to store or read TOTP secrets. Pass callbacks backed by
     * Renesans\Encryption\Encrypter (or another AEAD implementation) with a key stored outside
     * the database. Without callbacks secret operations fail closed instead of storing plaintext.
     */
    public function __construct(
        ConnectionInterface $connection,
        string $tablePrefix = '',
        ?Closure $clock = null,
        ?callable $encrypt = null,
        ?callable $decrypt = null,
    ) {
        parent::__construct($connection, $tablePrefix, $clock);

        if (($encrypt === null) !== ($decrypt === null)) {
            throw new InvalidArgumentException(
                'DatabaseTwoFactorStore requires both encrypt and decrypt callbacks or neither.',
            );
        }

        $this->encrypt = $encrypt === null ? null : Closure::fromCallable($encrypt);
        $this->decrypt = $decrypt === null ? null : Closure::fromCallable($decrypt);
    }

    public function storeSecret(string $userId, string $secretBytes): void
    {
        self::assertUserId($userId);
        self::assertSecret($secretBytes);
        $this->writeRow($userId, ['secret' => $this->sealSecret($secretBytes, $userId, 'secret')]);
    }

    public function getSecret(string $userId): ?string
    {
        self::assertUserId($userId);
        $row = $this->readRow($userId);

        if ($row === null || !array_key_exists('secret', $row) || $row['secret'] === null) {
            return null;
        }

        return $this->openSecret($row['secret'], $userId, 'secret');
    }

    public function storePendingSecret(string $userId, string $secretBytes): void
    {
        self::assertUserId($userId);
        self::assertSecret($secretBytes);
        $this->writeRow($userId, ['pending_secret' => $this->sealSecret($secretBytes, $userId, 'pending_secret')]);
    }

    public function getPendingSecret(string $userId): ?string
    {
        self::assertUserId($userId);
        $row = $this->readRow($userId);

        if ($row === null || !array_key_exists('pending_secret', $row) || $row['pending_secret'] === null) {
            return null;
        }

        return $this->openSecret($row['pending_secret'], $userId, 'pending_secret');
    }

    public function clearPendingSecret(string $userId): void
    {
        self::assertUserId($userId);
        $this->writeRow($userId, ['pending_secret' => null]);
    }

    public function storePendingRecoveryCodes(string $userId, array $hashedCodes): void
    {
        self::assertUserId($userId);
        $normalized = self::normalizeHashes($hashedCodes);

        if ($normalized === []) {
            $this->clearPendingRecoveryCodes($userId);

            return;
        }

        try {
            $payload = self::encodeJson($normalized);
        } catch (InvalidArgumentException $error) {
            throw new TwoFactorException('Unable to encode pending recovery codes.', 0, $error);
        }

        $this->writeRow($userId, ['pending_recovery_codes' => $payload]);
    }

    public function getPendingRecoveryCodes(string $userId): array
    {
        self::assertUserId($userId);
        $row = $this->readRow($userId);

        if ($row === null || !array_key_exists('pending_recovery_codes', $row) || $row['pending_recovery_codes'] === null) {
            return [];
        }

        try {
            $decoded = self::decodeJson($row['pending_recovery_codes']);
        } catch (InvalidArgumentException $error) {
            throw new TwoFactorException('Stored pending recovery codes are corrupted.', 0, $error);
        }

        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new TwoFactorException('Stored pending recovery codes are corrupted.');
        }

        $result = [];

        foreach ($decoded as $hash) {
            if (!is_string($hash) || $hash === '') {
                throw new TwoFactorException('Stored pending recovery codes are corrupted.');
            }

            $result[] = $hash;
        }

        return $result;
    }

    public function clearPendingRecoveryCodes(string $userId): void
    {
        self::assertUserId($userId);
        $this->writeRow($userId, ['pending_recovery_codes' => null]);
    }

    public function enable(string $userId): void
    {
        self::assertUserId($userId);
        $table = $this->table(TableNames::TWO_FACTOR_USERS);

        $this->run(function () use ($table, $userId): void {
            $now = $this->now();
            $sql = $this->cachedSql(
                'enable_two_factor',
                fn (): string => 'UPDATE ' . $table . ' SET ' . $this->column('enabled') . ' = ?, '
                    . $this->column('enabled_at') . ' = ?, ' . $this->column('updated_at') . ' = ?'
                    . ' WHERE ' . $this->column('user_id') . ' = ? AND '
                    . $this->column('secret') . ' IS NOT NULL',
            );
            $updated = $this->connection->execute($sql, [1, $now, $now, $userId]);

            if ($updated->affectedRows() === 1) {
                return;
            }

            $row = $this->readRow($userId);

            if ($row === null || !array_key_exists('secret', $row) || $row['secret'] === null) {
                throw new TwoFactorException('Cannot enable two-factor authentication without a stored secret.');
            }
        }, 'Failed to enable two-factor authentication', TwoFactorException::class);
    }

    public function disable(string $userId): void
    {
        self::assertUserId($userId);
        $this->writeRow($userId, ['enabled' => 0, 'enabled_at' => null]);
    }

    public function isEnabled(string $userId): bool
    {
        self::assertUserId($userId);
        $row = $this->readRow($userId);

        if ($row === null) {
            return false;
        }

        try {
            return self::decodeBool($row['enabled'] ?? null, 'enabled');
        } catch (InvalidArgumentException $error) {
            throw new TwoFactorException('Stored two-factor enabled flag is corrupted.', 0, $error);
        }
    }

    public function delete(string $userId): void
    {
        self::assertUserId($userId);

        $this->run(
            fn (): mixed => $this->deleteRow(TableNames::TWO_FACTOR_USERS, 'user_id', $userId),
            'Failed to delete two-factor state',
            TwoFactorException::class,
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function writeRow(string $userId, array $values): void
    {
        $now = $this->now();
        $updateColumns = array_keys($values);
        $updateColumns[] = 'updated_at';

        $this->run(
            fn (): int => $this->upsert(
                TableNames::TWO_FACTOR_USERS,
                [
                    'user_id',
                    'secret',
                    'pending_secret',
                    'pending_recovery_codes',
                    'enabled',
                    'enabled_at',
                    'created_at',
                    'updated_at',
                ],
                [
                    $userId,
                    $values['secret'] ?? null,
                    $values['pending_secret'] ?? null,
                    $values['pending_recovery_codes'] ?? null,
                    $values['enabled'] ?? 0,
                    $values['enabled_at'] ?? null,
                    $now,
                    $now,
                ],
                $updateColumns,
            ),
            'Failed to write two-factor state',
            TwoFactorException::class,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readRow(string $userId): ?array
    {
        return $this->run(
            fn (): ?array => $this->connection->query(
                $this->cachedSql(
                    'select_two_factor',
                    fn (): string => 'SELECT * FROM ' . $this->table(TableNames::TWO_FACTOR_USERS)
                        . ' WHERE ' . $this->column('user_id') . ' = ?',
                ),
                [$userId],
            )->first(),
            'Failed to read two-factor state',
            TwoFactorException::class,
        );
    }

    private function sealSecret(string $secretBytes, string $userId, string $field): string
    {
        if ($this->encrypt === null) {
            throw new TwoFactorException(
                'Two-factor secret encryption is not configured; pass encrypt and decrypt callbacks backed by an application key.',
            );
        }

        try {
            $payload = ($this->encrypt)($secretBytes, self::secretAad($userId, $field));
        } catch (Throwable $error) {
            throw new TwoFactorException('Failed to encrypt two-factor secret.', 0, $error);
        }

        if ($payload === '' || str_contains($payload, "\0")) {
            throw new TwoFactorException('Two-factor secret encryption returned an invalid payload.');
        }

        return $payload;
    }

    private function openSecret(mixed $stored, string $userId, string $field): string
    {
        if (!is_string($stored) || $stored === '') {
            throw new TwoFactorException('Stored two-factor secret is corrupted.');
        }

        if ($this->decrypt === null) {
            throw new TwoFactorException(
                'Two-factor secret decryption is not configured; pass encrypt and decrypt callbacks backed by the application key.',
            );
        }

        try {
            $plaintext = ($this->decrypt)($stored, self::secretAad($userId, $field));
        } catch (Throwable $error) {
            throw new TwoFactorException(
                'Stored two-factor secret cannot be decrypted; it is corrupted or was encrypted with another key. Legacy base64 secrets must be re-enrolled.',
                0,
                $error,
            );
        }

        if ($plaintext === '') {
            throw new TwoFactorException('Stored two-factor secret is corrupted.');
        }

        return $plaintext;
    }

    private static function secretAad(string $userId, string $field): string
    {
        return 'renesans:two-factor:' . $field . ':v1:' . $userId;
    }

    /**
     * @param array<array-key, mixed> $hashedCodes
     * @return list<string>
     */
    private static function normalizeHashes(array $hashedCodes): array
    {
        if (!array_is_list($hashedCodes)) {
            throw new InvalidArgumentException('Hashed recovery codes must be a list.');
        }

        $normalized = [];

        foreach ($hashedCodes as $hash) {
            if (!is_string($hash) || $hash === '') {
                throw new InvalidArgumentException('Hashed recovery codes must be non-empty strings.');
            }

            $normalized[] = $hash;
        }

        return $normalized;
    }

    private static function assertUserId(string $userId): void
    {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new InvalidArgumentException('User ID must be a non-empty string without null bytes.');
        }
    }

    private static function assertSecret(string $secretBytes): void
    {
        if ($secretBytes === '') {
            throw new InvalidArgumentException('Two-factor secret must not be empty.');
        }
    }
}
