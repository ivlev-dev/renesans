<?php

declare(strict_types=1);

namespace Renesans\WebDav;

use InvalidArgumentException;

final readonly class Lock
{
    public const DEPTH_ZERO = 0;
    public const DEPTH_INFINITY = -1;

    public function __construct(
        public string $token,
        public string $path,
        public LockScope $scope,
        public int $depth = self::DEPTH_INFINITY,
        public string $ownerXml = '',
        public int $timeout = 3600,
        public ?int $expiresAt = null,
        public ?int $createdAt = null,
    ) {
        if ($token === '') {
            throw new InvalidArgumentException('Lock token must not be empty');
        }

        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('Lock path must be absolute');
        }

        if ($depth !== self::DEPTH_ZERO && $depth !== self::DEPTH_INFINITY) {
            throw new InvalidArgumentException('Lock depth must be 0 or infinity');
        }

        if ($timeout <= 0) {
            throw new InvalidArgumentException('Lock timeout must be positive');
        }
    }

    public function isDeep(): bool
    {
        return $this->depth === self::DEPTH_INFINITY;
    }

    public function isExpired(?int $now = null): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        return $this->expiresAt <= ($now ?? \time());
    }

    public function withTimeout(int $timeout, int $now): self
    {
        return new self(
            $this->token,
            $this->path,
            $this->scope,
            $this->depth,
            $this->ownerXml,
            $timeout,
            $now + $timeout,
            $this->createdAt,
        );
    }

    public function covers(string $path): bool
    {
        if ($path === $this->path) {
            return true;
        }

        if (!$this->isDeep()) {
            return false;
        }

        return PathNormalizer::isDescendant($path, $this->path);
    }

    public function overlaps(string $path, int $depth): bool
    {
        if ($this->covers($path)) {
            return true;
        }

        if ($depth === self::DEPTH_INFINITY && PathNormalizer::isDescendant($this->path, $path)) {
            return true;
        }

        return false;
    }
}
