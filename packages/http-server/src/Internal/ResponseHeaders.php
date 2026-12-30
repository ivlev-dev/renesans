<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;

final class ResponseHeaders
{
    private const string NAME_CHARS = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    private const string VALUE_FORBIDDEN = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    /**
     * @return array<string, array{name: string, values: list<string>}>
     */
    public static function headerMap(ResponseInterface $response): array
    {
        if ($response instanceof Response) {
            return $response->getHeaderMap();
        }

        $raw = [];

        if (\method_exists($response, 'getHeaderMap')) {
            $candidate = $response->getHeaderMap();

            if (\is_array($candidate)) {
                $raw = $candidate;
            }
        }

        if ($raw === []) {
            foreach ($response->getHeaders() as $name => $values) {
                $raw[\strtolower((string) $name)] = ['name' => (string) $name, 'values' => $values];
            }
        }

        $headers = [];

        foreach ($raw as $key => $header) {
            if (!\is_array($header)) {
                continue;
            }

            $name = isset($header['name']) && \is_string($header['name']) ? $header['name'] : (string) $key;
            $values = $header['values'] ?? [];

            if (!\is_array($values) || !self::isValidName($name)) {
                continue;
            }

            $list = [];

            foreach ($values as $value) {
                if (!\is_scalar($value) && !$value instanceof \Stringable) {
                    continue;
                }

                $string = (string) $value;

                if (!self::isValidValue($string)) {
                    continue;
                }

                $list[] = \trim($string);
            }

            if ($list === []) {
                continue;
            }

            $headers[\strtolower($name)] = ['name' => $name, 'values' => $list];
        }

        return $headers;
    }

    public static function isValidName(string $name): bool
    {
        return $name !== '' && \strspn($name, self::NAME_CHARS) === \strlen($name);
    }

    public static function isValidValue(string $value): bool
    {
        return \strcspn($value, self::VALUE_FORBIDDEN) === \strlen($value);
    }
}
