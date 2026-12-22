<?php

declare(strict_types=1);

namespace Renesans\Auth;

final readonly class RememberTokenConsumeResult
{
    public const string STATUS_CONSUMED = 'consumed';

    public const string STATUS_REJECTED = 'rejected';

    public const string STATUS_REUSE = 'reuse';

    private function __construct(
        public string $status,
        public ?RememberToken $token = null,
        public ?string $reusedUserId = null,
    ) {
    }

    public static function consumed(RememberToken $token): self
    {
        return new self(self::STATUS_CONSUMED, $token);
    }

    public static function rejected(): self
    {
        return new self(self::STATUS_REJECTED);
    }

    public static function reused(string $userId): self
    {
        return new self(self::STATUS_REUSE, null, $userId);
    }

    public function isConsumed(): bool
    {
        return $this->status === self::STATUS_CONSUMED && $this->token !== null;
    }

    public function isReuse(): bool
    {
        return $this->status === self::STATUS_REUSE && $this->reusedUserId !== null && $this->reusedUserId !== '';
    }
}
