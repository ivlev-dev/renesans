<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\WebAuthn;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\WebAuthn\ChallengeData;
use Renesans\WebAuthn\ChallengeException;
use Renesans\WebAuthn\ChallengeStoreInterface;

final class DatabaseChallengeStore extends AbstractDatabaseStore implements ChallengeStoreInterface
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

    public function store(string $challenge, ChallengeData $data, int $ttl): void
    {
        if ($challenge === '') {
            throw new ChallengeException('Challenge must not be empty.');
        }

        if ($ttl < 1) {
            throw new ChallengeException('Challenge TTL must be at least one second.');
        }

        $now = $this->now();
        $expiresAt = $now + $ttl;

        if (!($data->challenge === $challenge && $data->createdAt === $now && $data->expiresAt === $expiresAt)) {
            $data = new ChallengeData(
                challenge: $challenge,
                type: $data->type,
                rpId: $data->rpId,
                userId: $data->userId,
                allowCredentials: $data->allowCredentials,
                createdAt: $now,
                expiresAt: $expiresAt,
                metadata: $data->metadata,
            );
        }

        try {
            $allowCredentials = $data->allowCredentials === null
                ? null
                : self::encodeJson($data->allowCredentials);
            $metadata = self::encodeJson($data->metadata);
        } catch (InvalidArgumentException $error) {
            throw new ChallengeException('Unable to encode challenge data.', 0, $error);
        }

        $key = hash('sha256', $challenge);

        $this->run(
            fn (): int => $this->upsert(
                TableNames::WEBAUTHN_CHALLENGES,
                [
                    'challenge_hash',
                    'challenge',
                    'type',
                    'user_id',
                    'allow_credentials',
                    'rp_id',
                    'created_at',
                    'expires_at',
                    'metadata',
                ],
                [
                    $key,
                    $data->challenge,
                    $data->type,
                    $data->userId,
                    $allowCredentials,
                    $data->rpId,
                    $data->createdAt,
                    $data->expiresAt,
                    $metadata,
                ],
            ),
            'Challenge store failed to persist challenge.',
            ChallengeException::class,
        );
    }

    public function consume(string $challenge, ?int $now = null): ?ChallengeData
    {
        if ($challenge === '') {
            return null;
        }

        $key = hash('sha256', $challenge);

        $row = $this->run(
            fn (): ?array => $this->popRow(TableNames::WEBAUTHN_CHALLENGES, 'challenge_hash', $key),
            'Challenge store operation failed.',
            ChallengeException::class,
        );

        if ($row === null) {
            return null;
        }

        $data = $this->decode($row);
        $currentTime = $now ?? $this->now();

        if ($currentTime >= $data->expiresAt) {
            return null;
        }

        return $data;
    }

    public function cleanup(?int $now = null): int
    {
        $currentTime = $now ?? $this->now();
        $table = $this->table(TableNames::WEBAUTHN_CHALLENGES);

        return $this->run(function () use ($table, $currentTime): int {
            $deleted = $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$currentTime],
            );
            $rows = $this->connection->query('SELECT * FROM ' . $table)->rows();
            $corrupt = [];

            foreach ($rows as $row) {
                if ($this->decodeOrNull($row) !== null) {
                    continue;
                }

                $hash = $row['challenge_hash'] ?? null;

                if (is_string($hash)) {
                    $corrupt[] = $hash;
                }
            }

            return $deleted->affectedRows()
                + $this->deleteByKeys(TableNames::WEBAUTHN_CHALLENGES, 'challenge_hash', $corrupt);
        }, 'Challenge store operation failed.', ChallengeException::class);
    }

    public function count(): int
    {
        return $this->run(
            fn (): int => $this->countRows(TableNames::WEBAUTHN_CHALLENGES),
            'Challenge store operation failed.',
            ChallengeException::class,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(array $row): ChallengeData
    {
        try {
            return $this->decodeRow($row);
        } catch (InvalidArgumentException $error) {
            throw new ChallengeException('Stored challenge data is invalid.', 0, $error);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decodeOrNull(array $row): ?ChallengeData
    {
        try {
            return $this->decodeRow($row);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decodeRow(array $row): ChallengeData
    {
        $allowRaw = $row['allow_credentials'] ?? null;
        $allowCredentials = null;

        if ($allowRaw !== null) {
            $allowCredentials = self::decodeStringList($allowRaw, 'allow_credentials');
        }

        $metadataRaw = self::decodeJson($row['metadata'] ?? null);

        if (!is_array($metadataRaw)) {
            throw new InvalidArgumentException('Stored challenge metadata is invalid.');
        }

        $metadata = [];

        foreach ($metadataRaw as $metaKey => $metaValue) {
            if (!is_string($metaKey)) {
                throw new InvalidArgumentException('Stored challenge metadata keys must be strings.');
            }

            $metadata[$metaKey] = $metaValue;
        }

        return new ChallengeData(
            challenge: self::decodeString($row['challenge'] ?? null, 'challenge'),
            type: self::decodeString($row['type'] ?? null, 'type'),
            rpId: self::decodeString($row['rp_id'] ?? null, 'rp_id'),
            userId: self::decodeNullableString($row['user_id'] ?? null, 'user_id'),
            allowCredentials: $allowCredentials,
            createdAt: self::decodeInt($row['created_at'] ?? null, 'created_at'),
            expiresAt: self::decodeInt($row['expires_at'] ?? null, 'expires_at'),
            metadata: $metadata,
        );
    }
}
