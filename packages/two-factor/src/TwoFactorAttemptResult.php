<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Renesans\Auth\UserInterface;

final readonly class TwoFactorAttemptResult
{
    public const string STATUS_FAILED = 'failed';

    public const string STATUS_AUTHENTICATED = 'authenticated';

    public const string STATUS_CHALLENGE_REQUIRED = 'challenge_required';

    private function __construct(
        public string $status,
        public ?UserInterface $user = null,
        public ?TwoFactorChallenge $challenge = null,
    ) {
    }

    public static function failed(): self
    {
        return new self(self::STATUS_FAILED);
    }

    public static function authenticated(UserInterface $user): self
    {
        return new self(self::STATUS_AUTHENTICATED, $user);
    }

    public static function challengeRequired(TwoFactorChallenge $challenge): self
    {
        return new self(self::STATUS_CHALLENGE_REQUIRED, null, $challenge);
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    public function isAuthenticated(): bool
    {
        return $this->status === self::STATUS_AUTHENTICATED;
    }

    public function isChallengeRequired(): bool
    {
        return $this->status === self::STATUS_CHALLENGE_REQUIRED;
    }
}
