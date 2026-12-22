<?php

declare(strict_types=1);

namespace Renesans\Http\Maintenance;

use Closure;
use RuntimeException;

/**
 * Maintenance mode flag backed by an explicit boolean, a flag file or a resolver.
 *
 * Resolution priority: resolver, then flag file, then the explicit boolean.
 * enable()/disable() update the runtime flag and, when a flag file is set,
 * create or remove that file.
 */
final class MaintenanceMode
{
    /**
     * @var (Closure(): mixed)|null
     */
    private readonly ?Closure $resolver;

    public function __construct(
        private bool $enabled = false,
        private readonly ?string $flagFile = null,
        ?callable $resolver = null,
    ) {
        if ($this->flagFile !== null && trim($this->flagFile) === '') {
            throw new \InvalidArgumentException('Maintenance flag file path must not be empty');
        }

        $this->resolver = $resolver === null
            ? null
            : ($resolver instanceof Closure ? $resolver : Closure::fromCallable($resolver));
    }

    public static function fromFlagFile(string $path): self
    {
        return new self(flagFile: $path);
    }

    public static function fromResolver(callable $resolver, bool $enabled = false): self
    {
        return new self($enabled, null, $resolver);
    }

    public function isEnabled(): bool
    {
        if ($this->resolver !== null) {
            return (bool) ($this->resolver)();
        }

        if ($this->flagFile !== null) {
            return is_file($this->flagFile);
        }

        return $this->enabled;
    }

    public function enable(): void
    {
        $this->enabled = true;

        if ($this->flagFile !== null && !is_file($this->flagFile)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $written = @file_put_contents($this->flagFile, '1');

            if ($written === false) {
                throw new RuntimeException("Unable to create maintenance flag file '{$this->flagFile}'");
            }
        }
    }

    public function disable(): void
    {
        $this->enabled = false;

        if ($this->flagFile !== null && is_file($this->flagFile)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@unlink($this->flagFile)) {
                throw new RuntimeException("Unable to remove maintenance flag file '{$this->flagFile}'");
            }
        }
    }

    public function flagFile(): ?string
    {
        return $this->flagFile;
    }
}
