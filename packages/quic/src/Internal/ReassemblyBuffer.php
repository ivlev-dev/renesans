<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

/**
 * Appends potentially out-of-order or overlapping chunks to a byte stream buffer.
 *
 * @internal
 */
final class ReassemblyBuffer
{
    /**
     * @param array<int, string> $pending
     */
    public static function append(string &$buffer, array &$pending, int $offset, string $data): string
    {
        if ($data === '') {
            return '';
        }

        $currentLength = \strlen($buffer);

        if ($offset < $currentLength) {
            $overlap = $currentLength - $offset;

            if ($overlap >= \strlen($data)) {
                return '';
            }

            $data = \substr($data, $overlap);
            $offset = $currentLength;
        }

        if ($offset > $currentLength) {
            $pending[$offset] = ($pending[$offset] ?? '') . $data;

            return '';
        }

        $buffer .= $data;
        $appended = $data;
        $bufferLength = \strlen($buffer);

        while (isset($pending[$bufferLength])) {
            $next = $pending[$bufferLength];
            unset($pending[$bufferLength]);
            $buffer .= $next;
            $appended .= $next;
            $bufferLength += \strlen($next);
        }

        return $appended;
    }
}
