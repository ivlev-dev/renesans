<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use Closure;
use InvalidArgumentException;
use Renesans\WebAuthn\Internal\Origin;

final readonly class WebAuthnOptions
{
    public string $rpId;

    /**
     * @var list<string>
     */
    public array $allowedOrigins;

    /**
     * @var (Closure(): int)|null
     */
    public ?Closure $clock;

    /**
     * @param array<mixed>|null $allowedOrigins
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        string $rpId,
        public string $rpName,
        ?array $allowedOrigins = null,
        public int $timeout = 60000,
        public int $challengeBytes = 32,
        public string $attestation = 'none',
        public string $userVerification = 'preferred',
        public string $residentKey = 'preferred',
        ?Closure $clock = null,
        public bool $allowUnverifiedX5c = false,
    ) {
        $normalizedRpId = strtolower($rpId);
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

        if (
            $normalizedRpId === ''
            || strlen($normalizedRpId) > 253
            || filter_var($normalizedRpId, FILTER_VALIDATE_IP) !== false
            || preg_match('/^' . $label . '(?:\.' . $label . ')*$/D', $normalizedRpId) !== 1
        ) {
            throw new InvalidArgumentException('WebAuthn rpId must be a lowercase ASCII domain name without scheme, port, or path.');
        }

        if ($this->rpName === '' || strlen($this->rpName) > 128) {
            throw new InvalidArgumentException('WebAuthn rpName must be a non-empty string of at most 128 bytes.');
        }

        if ($this->timeout < 1 || $this->timeout > 600000) {
            throw new InvalidArgumentException('WebAuthn timeout must be between 1 and 600000 milliseconds.');
        }

        if ($this->challengeBytes < 16 || $this->challengeBytes > 64) {
            throw new InvalidArgumentException('WebAuthn challengeBytes must be between 16 and 64.');
        }

        if (!in_array($this->attestation, ['none', 'packed'], true)) {
            throw new InvalidArgumentException('WebAuthn attestation must be none or packed.');
        }

        if (!in_array($this->userVerification, ['discouraged', 'preferred', 'required'], true)) {
            throw new InvalidArgumentException('WebAuthn userVerification must be discouraged, preferred, or required.');
        }

        if (!in_array($this->residentKey, ['discouraged', 'preferred', 'required'], true)) {
            throw new InvalidArgumentException('WebAuthn residentKey must be discouraged, preferred, or required.');
        }

        $this->rpId = $normalizedRpId;
        $origins = $allowedOrigins ?? ['https://' . $normalizedRpId];

        if ($origins === []) {
            throw new InvalidArgumentException('WebAuthn allowedOrigins must contain at least one origin.');
        }

        $normalizedOrigins = [];

        foreach ($origins as $origin) {
            if (!is_string($origin)) {
                throw new InvalidArgumentException('Every WebAuthn allowed origin must be a string.');
            }

            try {
                $normalizedOrigins[] = Origin::normalize($origin);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Invalid WebAuthn allowed origin: ' . $exception->getMessage(), 0, $exception);
            }
        }

        $this->allowedOrigins = array_values(array_unique($normalizedOrigins));
        $this->clock = $clock;
    }
}
