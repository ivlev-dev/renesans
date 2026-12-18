<?php

declare(strict_types=1);

namespace Renesans\Encryption;

final readonly class CompositeSecrets implements SecretsInterface
{
    /** @var list<SecretsInterface> */
    private array $providers;

    public function __construct(SecretsInterface ...$providers)
    {
        $this->providers = array_values($providers);
    }

    public function get(string $name, ?string $default = null): ?string
    {
        foreach ($this->providers as $provider) {
            $value = $provider->get($name, null);
            if ($value !== null) {
                return $value;
            }
        }

        return $default;
    }

    public function has(string $name): bool
    {
        foreach ($this->providers as $provider) {
            if ($provider->has($name)) {
                return true;
            }
        }

        return false;
    }
}
