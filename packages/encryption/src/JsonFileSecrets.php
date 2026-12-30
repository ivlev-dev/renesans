<?php

declare(strict_types=1);

namespace Renesans\Encryption;

use JsonException;

final class JsonFileSecrets implements SecretsInterface
{
    public const ENCRYPTED_PREFIX = 'enc:';

    /** @var array<string, string>|null */
    private ?array $values = null;

    private readonly int $encryptedPrefixLength;

    public function __construct(
        private readonly string $path,
        private readonly ?Encrypter $encrypter = null,
        private readonly string $encryptedPrefix = self::ENCRYPTED_PREFIX,
    ) {
        $this->encryptedPrefixLength = strlen($encryptedPrefix);
    }

    public function get(string $name, ?string $default = null): ?string
    {
        $values = $this->load();

        return $values[$name] ?? $default;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->load());
    }

    public function reload(): void
    {
        $this->values = null;
    }

    /**
     * @return array<string, string>
     */
    private function load(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }

        if (is_link($this->path)) {
            throw new SecretsException('Secrets file must not be a symbolic link');
        }

        if (!is_file($this->path) || !is_readable($this->path)) {
            throw new SecretsException('Secrets file is not readable');
        }

        $contents = file_get_contents($this->path);
        if ($contents === false) {
            throw new SecretsException('Unable to read secrets file');
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new SecretsException('Invalid JSON in secrets file', 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new SecretsException('Secrets file must contain a JSON object');
        }

        $values = [];
        foreach ($decoded as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new SecretsException('Secrets file must map string names to string values');
            }

            if ($this->encryptedPrefixLength > 0 && str_starts_with($value, $this->encryptedPrefix)) {
                if ($this->encrypter === null) {
                    throw new SecretsException('Encrypted secret cannot be decrypted without an encrypter');
                }
                try {
                    $value = $this->encrypter->decrypt(substr($value, $this->encryptedPrefixLength));
                } catch (SecretsException $error) {
                    throw $error;
                } catch (EncryptionException $error) {
                    throw new SecretsException(
                        'Unable to decrypt secret "' . $name . '": ' . $error->getMessage(),
                        0,
                        $error,
                    );
                }
            }

            $values[$name] = $value;
        }

        $this->values = $values;

        return $this->values;
    }
}
