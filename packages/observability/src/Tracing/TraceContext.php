<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

final class TraceContext
{
    private const ZERO_TRACE_ID = '00000000000000000000000000000000';

    private const ZERO_SPAN_ID = '0000000000000000';

    private const HEX_LOWER = '0123456789abcdef';

    private static bool $hasCachedTraceState = false;

    private static ?string $cachedTraceStateHeader = null;

    private static ?string $cachedTraceStateResult = null;

    public static function parse(string $traceparent, ?string $traceState = null): ?SpanContext
    {
        if (strlen($traceparent) !== 55) {
            return null;
        }

        if (
            $traceparent[0] !== '0'
            || $traceparent[1] !== '0'
            || $traceparent[2] !== '-'
            || $traceparent[35] !== '-'
            || $traceparent[52] !== '-'
        ) {
            return null;
        }

        $traceId = substr($traceparent, 3, 32);

        if ($traceId === self::ZERO_TRACE_ID || strspn($traceId, self::HEX_LOWER) !== 32) {
            return null;
        }

        $spanId = substr($traceparent, 36, 16);

        if ($spanId === self::ZERO_SPAN_ID || strspn($spanId, self::HEX_LOWER) !== 16) {
            return null;
        }

        $flags = substr($traceparent, 53, 2);

        if (strspn($flags, self::HEX_LOWER) !== 2) {
            return null;
        }

        return new SpanContext(
            $traceId,
            $spanId,
            (int) hexdec($flags),
            self::parseTraceState($traceState),
        );
    }

    public static function parseTraceparent(string $traceparent): ?SpanContext
    {
        return self::parse($traceparent);
    }

    public static function format(SpanContext $context): string
    {
        return sprintf(
            '00-%s-%s-%02x',
            $context->traceId,
            $context->spanId,
            $context->traceFlags,
        );
    }

    public static function formatTraceparent(SpanContext $context): string
    {
        return self::format($context);
    }

    public static function isValidTraceparent(string $traceparent): bool
    {
        return self::parse($traceparent) !== null;
    }

    public static function parseTraceState(?string $header): ?string
    {
        if ($header === null) {
            return null;
        }

        if (self::$hasCachedTraceState && self::$cachedTraceStateHeader === $header) {
            return self::$cachedTraceStateResult;
        }

        $result = self::parseTraceStateUncached($header);
        self::$hasCachedTraceState = true;
        self::$cachedTraceStateHeader = $header;
        self::$cachedTraceStateResult = $result;

        return $result;
    }

    private static function parseTraceStateUncached(string $header): ?string
    {
        $trimmed = trim($header);

        if ($trimmed === '' || strlen($trimmed) > 512) {
            return null;
        }

        $members = explode(',', $trimmed);

        if (count($members) > 32) {
            return null;
        }

        $normalized = [];
        $seen = [];

        foreach ($members as $member) {
            $member = trim($member);

            if ($member === '') {
                return null;
            }

            $equals = strpos($member, '=');

            if ($equals === false) {
                return null;
            }

            $key = substr($member, 0, $equals);
            $value = substr($member, $equals + 1);

            if (!self::isValidTraceStateKey($key)) {
                return null;
            }

            if (isset($seen[$key])) {
                return null;
            }

            if ($value === '' || strlen($value) > 256) {
                return null;
            }

            if (!self::isValidTraceStateValue($value)) {
                return null;
            }

            $seen[$key] = true;
            $normalized[] = $key . '=' . $value;
        }

        return implode(',', $normalized);
    }

    public static function isValidTraceState(string $header): bool
    {
        return self::parseTraceState($header) !== null;
    }

    public static function generateTraceId(): string
    {
        do {
            $traceId = bin2hex(random_bytes(16));
        } while ($traceId === self::ZERO_TRACE_ID);

        return $traceId;
    }

    public static function generateSpanId(): string
    {
        do {
            $spanId = bin2hex(random_bytes(8));
        } while ($spanId === self::ZERO_SPAN_ID);

        return $spanId;
    }

    private static function isValidTraceStateKey(string $key): bool
    {
        $length = strlen($key);

        if ($length === 0 || $length > 256) {
            return false;
        }

        $at = strpos($key, '@');

        if ($at === false) {
            $first = $key[0];

            if ($first < 'a' || $first > 'z') {
                return false;
            }

            for ($index = 1; $index < $length; $index++) {
                if (!self::isKeyTailChar($key[$index])) {
                    return false;
                }
            }

            return true;
        }

        if ($at < 1 || $at > 241) {
            return false;
        }

        $first = $key[0];

        if (
            !(($first >= 'a' && $first <= 'z')
                || ($first >= '0' && $first <= '9'))
        ) {
            return false;
        }

        for ($index = 1; $index < $at; $index++) {
            if (!self::isKeyTailChar($key[$index])) {
                return false;
            }
        }

        $tenantLength = $length - $at - 1;

        if ($tenantLength < 1 || $tenantLength > 14) {
            return false;
        }

        $tenantFirst = $key[$at + 1];

        if ($tenantFirst < 'a' || $tenantFirst > 'z') {
            return false;
        }

        for ($index = $at + 2; $index < $length; $index++) {
            if (!self::isKeyTailChar($key[$index])) {
                return false;
            }
        }

        return true;
    }

    private static function isKeyTailChar(string $char): bool
    {
        return ($char >= 'a' && $char <= 'z')
            || ($char >= '0' && $char <= '9')
            || $char === '_'
            || $char === '*'
            || $char === '/'
            || $char === '-';
    }

    private static function isValidTraceStateValue(string $value): bool
    {
        $length = strlen($value);

        for ($index = 0; $index < $length; $index++) {
            $char = ord($value[$index]);

            if ($char < 0x20 || $char > 0x7E || $char === 0x2C || $char === 0x3D) {
                return false;
            }
        }

        return true;
    }
}
