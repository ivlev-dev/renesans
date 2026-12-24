<?php

declare(strict_types=1);

namespace Renesans\Server\Internal;

final class AcceptFailureClassifier
{
    public static function classify(?string $message): AcceptFailureKind
    {
        if ($message === null) {
            return AcceptFailureKind::Other;
        }

        $normalized = \strtolower($message);

        if (\str_contains($normalized, 'too many open files')) {
            return AcceptFailureKind::ResourceExhausted;
        }

        if (\str_contains($normalized, 'resource temporarily unavailable')
            || \str_contains($normalized, 'operation would block')
            || \str_contains($normalized, 'try again')
            || \str_contains($normalized, 'interrupted system call')
            || \str_contains($normalized, 'connection timed out')
        ) {
            return AcceptFailureKind::WouldBlock;
        }

        return AcceptFailureKind::Other;
    }
}
