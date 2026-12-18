<?php

declare(strict_types=1);

namespace Renesans\Cookie;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ServerRequestInterface;

final class CookieParser
{
    private const string TOKEN = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";
    private const string DIGITS = '0123456789';

    private static ?DateTimeZone $utc = null;

    private string $lastDateValue = '';

    private ?DateTimeImmutable $lastDate = null;

    /**
     * @return array<string, string>
     */
    public function parseCookieHeader(string $header): array
    {
        $result = [];

        foreach (explode(';', $header) as $pair) {
            $pair = trim($pair);

            if ($pair === '') {
                continue;
            }

            $separator = strpos($pair, '=');

            if ($separator === false) {
                continue;
            }

            $name = trim(substr($pair, 0, $separator));

            if ($name === '' || strspn($name, self::TOKEN) !== strlen($name)) {
                continue;
            }

            $rawValue = trim(substr($pair, $separator + 1));

            if (strlen($rawValue) >= 2 && $rawValue[0] === '"' && $rawValue[strlen($rawValue) - 1] === '"') {
                $rawValue = substr($rawValue, 1, -1);
            }

            $result[$name] = str_contains($rawValue, '%') ? rawurldecode($rawValue) : $rawValue;
        }

        return $result;
    }

    public function parseSetCookieHeader(string $header): ?Cookie
    {
        $segments = explode(';', $header);
        $first = trim($segments[0]);
        $separator = strpos($first, '=');

        if ($separator === false) {
            return null;
        }

        $name = trim(substr($first, 0, $separator));
        $rawValue = trim(substr($first, $separator + 1));

        if (strlen($rawValue) >= 2 && $rawValue[0] === '"' && $rawValue[strlen($rawValue) - 1] === '"') {
            $rawValue = substr($rawValue, 1, -1);
        }

        $expiresAt = null;
        $maxAge = null;
        $path = '/';
        $domain = null;
        $secure = false;
        $httpOnly = false;
        $sameSite = SameSite::Lax;
        $partitioned = false;
        $segmentCount = count($segments);

        for ($index = 1; $index < $segmentCount; $index++) {
            $segment = trim($segments[$index]);

            if ($segment === '') {
                continue;
            }

            $separator = strpos($segment, '=');

            if ($separator === false) {
                $attribute = strtolower($segment);
                $attributeValue = '';
            } else {
                $attribute = strtolower(trim(substr($segment, 0, $separator)));
                $attributeValue = trim(substr($segment, $separator + 1));
            }

            switch ($attribute) {
                case 'expires':
                    $expiresAt = $this->parseDate($attributeValue);
                    break;
                case 'max-age':
                    $parsedMaxAge = $this->parseInteger($attributeValue);

                    if ($parsedMaxAge !== null) {
                        $maxAge = $parsedMaxAge;
                    }
                    break;
                case 'path':
                    if ($attributeValue !== '' && $attributeValue[0] === '/') {
                        $path = $attributeValue;
                    }
                    break;
                case 'domain':
                    $normalizedDomain = $this->normalizeDomain($attributeValue);

                    if ($normalizedDomain !== null) {
                        $domain = $normalizedDomain;
                    }
                    break;
                case 'secure':
                    $secure = true;
                    break;
                case 'httponly':
                    $httpOnly = true;
                    break;
                case 'samesite':
                    $parsedSameSite = $this->parseSameSite($attributeValue);

                    if ($parsedSameSite !== null) {
                        $sameSite = $parsedSameSite;
                    }
                    break;
                case 'partitioned':
                    $partitioned = true;
                    break;
            }
        }

        try {
            return new Cookie(
                $name,
                str_contains($rawValue, '%') ? rawurldecode($rawValue) : $rawValue,
                $expiresAt,
                $maxAge,
                $path,
                $domain,
                $secure,
                $httpOnly,
                $sameSite,
                $partitioned,
            );
        } catch (InvalidCookieException) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    public function fromRequest(ServerRequestInterface $request): array
    {
        $params = $request->getCookieParams();

        if ($params !== []) {
            $result = [];

            foreach ($params as $name => $value) {
                if (is_string($name) && (is_string($value) || is_int($value) || is_float($value))) {
                    $result[$name] = (string) $value;
                }
            }

            return $result;
        }

        $header = $request->getHeader('Cookie');

        if ($header === []) {
            return [];
        }

        if (count($header) === 1) {
            return $this->parseCookieHeader($header[0]);
        }

        return $this->parseCookieHeader(implode('; ', $header));
    }

    private function parseDate(string $value): ?DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }

        if ($this->lastDate !== null && $this->lastDateValue === $value) {
            return clone $this->lastDate;
        }

        $parsed = $this->parseDateValue($value);

        if ($parsed !== null) {
            $this->lastDateValue = $value;
            $this->lastDate = $parsed;
        }

        return $parsed;
    }

    private function parseDateValue(string $value): ?DateTimeImmutable
    {
        $utc = self::$utc ??= new DateTimeZone('UTC');
        $formats = [
            'D, d M Y H:i:s \G\M\T',
            'l, d-M-y H:i:s \G\M\T',
            'D M j H:i:s Y',
        ];

        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $utc);

            if ($date !== false) {
                $errors = DateTimeImmutable::getLastErrors();

                if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                    return $date;
                }
            }
        }

        $timestamp = strtotime($value);

        if ($timestamp === false) {
            return null;
        }

        return (new DateTimeImmutable('@' . $timestamp))->setTimezone($utc);
    }

    private function normalizeDomain(string $domain): ?string
    {
        $normalized = ltrim($domain, '.');

        return $normalized === '' ? null : strtolower($normalized);
    }

    private function parseSameSite(string $value): ?SameSite
    {
        return match (strtolower($value)) {
            'lax' => SameSite::Lax,
            'strict' => SameSite::Strict,
            'none' => SameSite::None,
            default => null,
        };
    }

    private function parseInteger(string $value): ?int
    {
        if ($value === '') {
            return null;
        }

        $digits = $value[0] === '-' ? substr($value, 1) : $value;

        if ($digits === '' || strspn($digits, self::DIGITS) !== strlen($digits)) {
            return null;
        }

        return (int) $value;
    }
}
