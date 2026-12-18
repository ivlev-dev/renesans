<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use InvalidArgumentException;

final readonly class ChallengeData
{
    /**
     * @var list<string>|null
     */
    public ?array $allowCredentials;

    /**
     * @var array<string, mixed>
     */
    public array $metadata;

    /**
     * @param array<mixed>|null $allowCredentials
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $type,
        public ?string $userId,
        ?array $allowCredentials,
        public string $rpId,
        public int $createdAt,
        public int $expiresAt,
        array $metadata = [],
        public string $challenge = '',
    ) {
        if ($this->type !== 'registration' && $this->type !== 'authentication') {
            throw new InvalidArgumentException('Challenge type must be registration or authentication.');
        }

        if ($this->rpId === '') {
            throw new InvalidArgumentException('Challenge rpId must not be empty.');
        }

        if ($this->createdAt < 0 || $this->expiresAt < $this->createdAt) {
            throw new InvalidArgumentException('Challenge timestamps are invalid.');
        }

        if ($allowCredentials === null) {
            $this->allowCredentials = null;
        } else {
            foreach ($allowCredentials as $credentialId) {
                if (!is_string($credentialId) || $credentialId === '') {
                    throw new InvalidArgumentException('Allowed credential IDs must be non-empty strings.');
                }
            }

            $this->allowCredentials = array_values($allowCredentials);
        }

        $this->metadata = $metadata;
    }
}
