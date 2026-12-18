<?php

declare(strict_types=1);

namespace Renesans\Mailer\Internal;

final readonly class SmtpResponse
{
    /**
     * @param list<string> $lines
     */
    public function __construct(
        public int $code,
        public array $lines,
    ) {
    }

    public function message(): string
    {
        return implode("\n", $this->lines);
    }
}
