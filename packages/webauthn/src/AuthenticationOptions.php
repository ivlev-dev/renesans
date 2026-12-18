<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

final readonly class AuthenticationOptions
{
    /**
     * @param array<string, mixed> $publicKey
     */
    public function __construct(
        public string $challenge,
        public array $publicKey,
    ) {
    }

    /**
     * @return array{challenge: string, publicKey: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'challenge' => $this->challenge,
            'publicKey' => $this->publicKey,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
